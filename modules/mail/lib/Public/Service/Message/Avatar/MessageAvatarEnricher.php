<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Avatar;

use Bitrix\Mail\Helper\Dto\MailMessage;
use Bitrix\Mail\Internal\Service\Draft\DraftRecipientPhotos;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\Public\Service\Mailbox\Avatar\MailboxAvatarService;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\ItemCollection;

/**
 * Puts the photos of people into the letters and rows this module hands to clients that draw them themselves
 * (mobile mail): the address whose email matches the photo gets `customData.avatarUri`, a participant of
 * a conversation row gets `avatarUri`. Without a photo nothing is added and the client keeps its initials.
 * The caller has already checked access to the letters it passes.
 */
final class MessageAvatarEnricher
{
	public const KEY = 'avatarUri';

	/** @var \Closure(int[] $messageIds): array */
	private readonly \Closure $rowsLoader;
	/** @var \Closure(array $rows, int $userId, string $messageAccessToken): array */
	private readonly \Closure $presenter;
	/** @var \Closure(int[] $mailboxIds): array */
	private readonly \Closure $mailboxUrls;
	/** @var \Closure(array $row): ?array */
	private readonly \Closure $personResolver;
	/** @var \Closure(array[] $draftRows): array */
	private readonly \Closure $draftPhotos;

	public function __construct(
		?\Closure $rowsLoader = null,
		?\Closure $presenter = null,
		?\Closure $mailboxUrls = null,
		?\Closure $personResolver = null,
		?\Closure $draftPhotos = null,
	)
	{
		$this->rowsLoader = $rowsLoader ?? self::queryRows(...);
		$this->presenter = $presenter
			?? static fn (array $rows, int $userId, string $messageAccessToken): array =>
				(new MessageAvatarService())->presentPrimary($rows, $userId, messageAccessToken: $messageAccessToken)
		;
		$this->mailboxUrls = $mailboxUrls
			?? static fn (array $mailboxIds): array => (new MailboxAvatarService())->getUrls($mailboxIds)
		;
		$this->personResolver = $personResolver
			?? static fn (array $row): ?array => (new MessageAvatarService())->resolvePrimaryPerson($row)
		;
		$this->draftPhotos = $draftPhotos
			?? static fn (array $draftRows): array => (new DraftRecipientPhotos())->applyToRows($draftRows)
		;
	}

	/**
	 * @param MailMessage[] $messages
	 * @param bool $withMailboxPhoto An outgoing message also shows the photo of its mailbox as the sender
	 * @param string $messageAccessToken Token the messages were opened with outside a mailbox (CRM)
	 * @return MailMessage[]
	 */
	public function enrichMessages(
		array $messages,
		int $userId,
		bool $withMailboxPhoto = false,
		string $messageAccessToken = '',
	): array
	{
		$byId = [];
		foreach ($messages as $message)
		{
			if ($message instanceof MailMessage && isset($message->id) && $message->id > 0)
			{
				$byId[$message->id] = $message;
			}
		}

		$rows = $this->loadRows(array_keys($byId), $userId);
		$avatars = $this->present($rows, $userId, $messageAccessToken);
		$mailboxUrls = $withMailboxPhoto ? $this->loadMailboxUrls($byId) : [];
		foreach ($byId as $messageId => $message)
		{
			if (isset($avatars[$messageId]))
			{
				$this->attachToMessage($message, $avatars[$messageId]);
			}

			$mailboxUrl = $mailboxUrls[(int)$message->mailboxId] ?? null;
			if ($mailboxUrl !== null && isset($message->from) && $this->isOutgoing($message))
			{
				$this->attachToFirst($message->from, $mailboxUrl, $this->mailboxEmailOf($rows[$messageId] ?? []));
			}
		}

		return $messages;
	}

	/**
	 * Rows of a grouped page: a single message carries its row model under `message`, a conversation names
	 * its people in `participants`, the photo is that of the letter heading it. The mailbox itself, among the
	 * participants or as the sender of an outgoing letter, shows the photo of the mailbox. A conversation also
	 * names the person its avatar shows, as the web list does, in `avatarPerson`; a draft row gets the shared
	 * photos of its recipients.
	 */
	public function enrichConversationRows(array $items, int $userId): array
	{
		$messageIds = [];
		foreach ($items as $item)
		{
			$messageId = $this->rowMessageId($item);
			if ($messageId > 0)
			{
				$messageIds[] = $messageId;
			}
		}

		$rows = $this->loadRows($messageIds, $userId);
		$avatars = $this->present($rows, $userId);
		$mailboxUrls = $this->loadMailboxUrlsOfRows($rows);
		foreach ($items as &$item)
		{
			$row = $rows[$this->rowMessageId($item)] ?? null;
			if ($row === null || !is_array($item))
			{
				continue;
			}

			$avatar = $avatars[(int)$row['MESSAGE_ID']] ?? null;
			$mailboxUrl = $mailboxUrls[(int)($row['MAILBOX_ID'] ?? 0)] ?? null;
			$mailboxEmail = $this->mailboxEmailOf($row);

			if (is_array($item['message'] ?? null))
			{
				$item['message'] = $this->enrichRowMessage($item['message'], $avatar, $mailboxUrl, $mailboxEmail);
			}

			if (is_array($item['participants'] ?? null))
			{
				$item['participants'] = $this->enrichParticipants(
					$item['participants'],
					$avatar,
					$mailboxEmail === '' ? null : ['email' => $mailboxEmail, 'src' => $mailboxUrl],
				);
				$person = $this->resolveAvatarPerson($row, $avatar, $mailboxEmail, $mailboxUrl);
				if ($person !== null)
				{
					$item['avatarPerson'] = $person;
				}
			}
		}
		unset($item);

		return $userId > 0 ? $this->enrichDraftRows($items) : $items;
	}

	/**
	 * @return array{email: string, name: string, avatarUri?: string}|null
	 */
	private function resolveAvatarPerson(array $row, ?array $avatar, string $mailboxEmail, ?string $mailboxUrl): ?array
	{
		$person = ($this->personResolver)($row);
		if (!is_array($person) || !is_string($person['email'] ?? null) || $person['email'] === '')
		{
			return null;
		}

		if ($avatar !== null && $this->sameEmail($person['email'], $avatar['email']))
		{
			$person[self::KEY] = $avatar['src'];
		}
		elseif ($mailboxUrl !== null && $this->sameEmail($person['email'], $mailboxEmail))
		{
			$person[self::KEY] = $mailboxUrl;
		}

		return $person;
	}

	/**
	 * Drafts of a grouped page or of an expanded conversation carry their row model under `draft`: its recipients
	 * get the shared photos as in the drafts list, and the participants of a draft row follow them.
	 */
	private function enrichDraftRows(array $items): array
	{
		$drafts = [];
		foreach ($items as $key => $item)
		{
			if (is_array($item) && is_array($item['draft'] ?? null))
			{
				$drafts[$key] = $item['draft'];
			}
		}
		if ($drafts === [])
		{
			return $items;
		}

		foreach (($this->draftPhotos)($drafts) as $key => $draft)
		{
			$items[$key]['draft'] = $draft;
			if (!is_array($items[$key]['participants'] ?? null))
			{
				continue;
			}

			foreach ($draft['recipients'] ?? [] as $recipient)
			{
				$photo = $recipient['avatar'] ?? null;
				if (!is_array($recipient) || !is_string($photo) || $photo === '')
				{
					continue;
				}

				$photoOwner = ['email' => mb_strtolower(trim((string)($recipient['email'] ?? ''))), 'src' => $photo];
				$items[$key]['participants'] = $this->enrichParticipants(
					$items[$key]['participants'],
					$photoOwner,
					null,
				);
			}
		}

		return $items;
	}

	/** Letters of an expanded conversation: each carries its row model under `message`. */
	public function enrichConversationItemsPage(array $page, int $userId): array
	{
		if (is_array($page['items'] ?? null))
		{
			$page['items'] = $this->enrichConversationRows($page['items'], $userId);
		}

		return $page;
	}

	/** @return array<int, array> Rows of the messages by id */
	private function loadRows(array $messageIds, int $userId): array
	{
		$messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
		if ($messageIds === [] || $userId <= 0)
		{
			return [];
		}

		$rows = [];
		foreach (($this->rowsLoader)($messageIds) as $row)
		{
			$rows[(int)$row['MESSAGE_ID']] = $row;
		}

		return $rows;
	}

	/** @return array<int, array{email: string, src: string}> */
	private function present(array $rows, int $userId, string $messageAccessToken = ''): array
	{
		return $rows === [] ? [] : ($this->presenter)(array_values($rows), $userId, $messageAccessToken);
	}

	private function loadMailboxUrlsOfRows(array $rows): array
	{
		$mailboxIds = array_values(array_unique(array_filter(array_map(
			static fn (array $row): int => (int)($row['MAILBOX_ID'] ?? 0),
			$rows,
		))));

		return $mailboxIds === [] ? [] : ($this->mailboxUrls)($mailboxIds);
	}

	/**
	 * A letter counts as outgoing when the mailbox is only its Reply-To as well: the photo of the mailbox goes
	 * to the sender only when the sender is the mailbox itself.
	 */
	private function enrichRowMessage(array $message, ?array $avatar, ?string $mailboxUrl, string $mailboxEmail): array
	{
		if ($avatar !== null)
		{
			$message = $this->attachToRowMessage($message, $avatar);
		}

		$isOutgoing = (int)($message['direction'] ?? 0) === MailMessage::DIRECTION_OUTGOING;
		if ($mailboxUrl === null || !$isOutgoing)
		{
			return $message;
		}

		$from = $message['from'] ?? null;
		if ($from instanceof ItemCollection)
		{
			$this->attachToFirst($from, $mailboxUrl, $mailboxEmail);
		}
		elseif (
			is_array($from)
			&& is_array($from[0] ?? null)
			&& !isset($from[0]['customData'][self::KEY])
			&& $this->sameEmail($from[0]['customData']['email'] ?? null, $mailboxEmail)
		)
		{
			$message['from'][0]['customData'][self::KEY] = $mailboxUrl;
		}

		return $message;
	}

	/**
	 * @param array{email: string, src: ?string}|null $mailbox
	 */
	private function enrichParticipants(array $participants, ?array $avatar, ?array $mailbox): array
	{
		foreach ($participants as $key => $participant)
		{
			if (!is_array($participant))
			{
				continue;
			}

			$email = $participant['email'] ?? null;
			if ($avatar !== null && $this->sameEmail($email, $avatar['email']))
			{
				$participants[$key][self::KEY] = $avatar['src'];
			}
			elseif ($mailbox !== null && $mailbox['src'] !== null && $this->sameEmail($email, $mailbox['email']))
			{
				$participants[$key][self::KEY] = $mailbox['src'];
			}
		}

		return $participants;
	}

	/** @param MailMessage[] $messages */
	private function loadMailboxUrls(array $messages): array
	{
		$mailboxIds = [];
		foreach ($messages as $message)
		{
			if ($this->isOutgoing($message) && (int)$message->mailboxId > 0)
			{
				$mailboxIds[(int)$message->mailboxId] = (int)$message->mailboxId;
			}
		}

		return $mailboxIds === [] ? [] : ($this->mailboxUrls)(array_values($mailboxIds));
	}

	private function isOutgoing(MailMessage $message): bool
	{
		return isset($message->direction) && $message->direction === MailMessage::DIRECTION_OUTGOING;
	}

	private function rowMessageId(mixed $item): int
	{
		if (!is_array($item))
		{
			return 0;
		}

		return (int)($item['message']['id'] ?? $item['messageId'] ?? $item['representativeMessageId'] ?? 0);
	}

	/** The first address whose email is the one of the photo gets it: senders first, then recipients. */
	private function attachToMessage(MailMessage $message, array $avatar): void
	{
		if (isset($message->from) && $this->attachToItems($message->from, $avatar))
		{
			return;
		}

		if (isset($message->to))
		{
			$this->attachToItems($message->to, $avatar);
		}
	}

	private function attachToItems(ItemCollection $items, array $avatar): bool
	{
		foreach ($items->getAll() as $item)
		{
			if ($this->sameEmail($item->getCustomData()->get('email'), $avatar['email']))
			{
				$item->getCustomData()->set(self::KEY, $avatar['src']);

				return true;
			}
		}

		return false;
	}

	/** A row model of a grouped page: its address lists are collections or, once serialized, plain arrays. */
	private function attachToRowMessage(array $message, array $avatar): array
	{
		foreach (['from', 'to'] as $field)
		{
			$addresses = $message[$field] ?? null;
			if ($addresses instanceof ItemCollection)
			{
				if ($this->attachToItems($addresses, $avatar))
				{
					return $message;
				}

				continue;
			}

			if (!is_array($addresses))
			{
				continue;
			}

			foreach ($addresses as $key => $address)
			{
				if (is_array($address) && $this->sameEmail($address['customData']['email'] ?? null, $avatar['email']))
				{
					$message[$field][$key]['customData'][self::KEY] = $avatar['src'];

					return $message;
				}
			}
		}

		return $message;
	}

	/** The photo of the mailbox goes to the first sender only when that sender is the mailbox itself. */
	private function attachToFirst(ItemCollection $items, string $url, string $mailboxEmail): void
	{
		$first = $items->getAll()[0] ?? null;
		if (
			$first instanceof Item
			&& $first->getCustomData()->get(self::KEY) === null
			&& $this->sameEmail($first->getCustomData()->get('email'), $mailboxEmail)
		)
		{
			$first->getCustomData()->set(self::KEY, $url);
		}
	}

	private function mailboxEmailOf(array $row): string
	{
		return mb_strtolower(trim((string)($row['MAILBOX_EMAIL'] ?? '')));
	}

	private function sameEmail(mixed $left, string $right): bool
	{
		return is_string($left) && $left !== '' && mb_strtolower(trim($left)) === $right;
	}

	/**
	 * Address fields as the mail module stores them. A field cut at its column length is not restored from
	 * the header: only its first address is read, and that one survives the cut.
	 */
	private static function queryRows(array $messageIds): array
	{
		$rows = MailMessageTable::query()
			->setSelect(['MESSAGE_ID' => 'ID', 'MAILBOX_ID', 'FIELD_FROM', 'FIELD_TO', 'FIELD_CC', 'FIELD_BCC'])
			->addSelect('MAILBOX.EMAIL', 'MAILBOX_EMAIL')
			->whereIn('ID', $messageIds)
			->fetchAll()
		;

		return array_map(static fn (array $row): array => ['MESSAGE_ID' => (int)$row['MESSAGE_ID']] + $row, $rows);
	}
}

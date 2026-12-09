<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Psr\Log\LoggerInterface;

/**
 * Tells the one who invited colleagues into the chat of a process whom the chat did not take: a colleague
 * without the right to the discussion of the process is left out of the chat silently otherwise.
 *
 * Only the one who invited is told: the colleagues left out learn nothing of the process. Every invitation
 * brings a notification of its own, so the notification carries no tag.
 *
 * The refusal is already applied when the notification is sent, so nothing that goes wrong here leaves
 * the sending: a notification that did not reach its recipient is worth a line of diagnostics and nothing
 * more. The messenger is an optional module: a portal without it has nowhere to put the notification.
 */
class ChatInviteRefusalNotification
{
	/**
	 * The type of the notification in the settings of a person ({@see \Bitrix\Bizproc\Integration\NotifySchema}).
	 */
	public const NOTIFY_EVENT = 'workflow_chat_invite_refused';

	private const NOTIFY_MODULE = 'bizproc';
	private const PROCESS_PATH = '/company/personal/bizproc/';
	private const LOGGER_ID = 'bizproc.workflow.chat';
	private const BOT_EXTERNAL_AUTH_ID = 'bot';

	/**
	 * @param list<int> $refusedUserIds the invited colleagues the chat did not take
	 */
	public function send(int $initiatorId, string $workflowId, array $refusedUserIds): void
	{
		try
		{
			$this->notify($initiatorId, $workflowId, $refusedUserIds);
		}
		catch (\Throwable $error)
		{
			$this->getLogger()?->warning(
				'Bizproc: the one who invited was not told about the colleagues left out of the chat: {message}',
				[
					'workflowId' => $workflowId,
					'initiatorId' => $initiatorId,
					'message' => $error->getMessage(),
					'errorClass' => get_class($error),
				],
			);
		}
	}

	/** The only member a test replaces: everything above it is the notification itself. */
	protected function add(array $fields): void
	{
		\CIMNotify::Add($fields);
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics to.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}

	private function notify(int $initiatorId, string $workflowId, array $refusedUserIds): void
	{
		$userIds = self::normalize($refusedUserIds);
		if ($initiatorId <= 0 || $userIds === [] || !Loader::includeModule('im'))
		{
			return;
		}

		$names = self::namesOf($userIds);
		if ($names === [])
		{
			return;
		}

		$title = self::processTitleOf($workflowId);
		$url = self::processUrl($workflowId);

		$this->add([
			'TO_USER_ID' => $initiatorId,
			'FROM_USER_ID' => 0,
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => self::NOTIFY_MODULE,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			// the messenger resolves both closures in the language of the recipient
			'NOTIFY_MESSAGE' => static fn(?string $languageId = null): string => self::text(
				self::usersWithMarkup($names),
				$title === '' ? null : self::processWithMarkup(self::neutralized($title), $url),
				$languageId,
			),
			'NOTIFY_MESSAGE_OUT' => static fn(?string $languageId = null): string => self::text(
				implode(', ', array_map(self::withoutBrackets(...), $names)),
				$title === '' ? null : self::withoutBrackets($title),
				$languageId,
			),
		]);
	}

	/**
	 * A process without a name is told about by a phrase of its own, with no process in it at all: a word
	 * standing in for the name would read as the name, and there is nothing to lead to by it either.
	 */
	private static function text(string $users, ?string $process, ?string $languageId): string
	{
		if ($process === null)
		{
			return (string)Loc::getMessage(
				'BIZPROC_IM_CHAT_INVITE_REFUSED_MESSAGE_UNTITLED',
				['#USERS#' => $users],
				$languageId,
			);
		}

		return (string)Loc::getMessage(
			'BIZPROC_IM_CHAT_INVITE_REFUSED_MESSAGE',
			[
				'#USERS#' => $users,
				'#PROCESS#' => $process,
			],
			$languageId,
		);
	}

	/**
	 * @param array<int, string> $names
	 */
	private static function usersWithMarkup(array $names): string
	{
		$mentions = [];
		foreach ($names as $userId => $name)
		{
			$mentions[] = '[USER=' . $userId . ']' . self::neutralized($name) . '[/USER]';
		}

		return implode(', ', $mentions);
	}

	private static function processWithMarkup(string $label, string $url): string
	{
		return $url === '' ? $label : '[URL=' . $url . ']' . $label . '[/URL]';
	}

	/**
	 * The names of the active colleagues among the given ones, in the given order, formatted the way the site
	 * names people. A bot, an inactive account and an unknown id are no colleagues to tell about.
	 *
	 * @param list<int> $userIds
	 * @return array<int, string> name by id
	 */
	private static function namesOf(array $userIds): array
	{
		$rows = UserTable::query()
			->setSelect(['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'TITLE', 'EMAIL'])
			->whereIn('ID', $userIds)
			->where('ACTIVE', 'Y')
			->where(
				Query::filter()
					->logic('or')
					->whereNull('EXTERNAL_AUTH_ID')
					->whereNot('EXTERNAL_AUTH_ID', self::BOT_EXTERNAL_AUTH_ID)
			)
			->fetchAll()
		;

		$found = [];
		foreach ($rows as $row)
		{
			$found[(int)$row['ID']] = $row;
		}

		$nameFormat = \CSite::GetNameFormat(false);
		$names = [];
		foreach ($userIds as $userId)
		{
			if (isset($found[$userId]))
			{
				$names[$userId] = (string)\CUser::FormatName($nameFormat, $found[$userId], true, false);
			}
		}

		return $names;
	}

	private static function processTitleOf(string $workflowId): string
	{
		if (trim($workflowId) === '')
		{
			return '';
		}

		$state = \CBPStateService::getWorkflowStateInfo($workflowId);

		return is_array($state) ? trim(WorkflowChatTitle::fromState($state)) : '';
	}

	private static function processUrl(string $workflowId): string
	{
		$workflowId = trim($workflowId);

		return $workflowId === '' ? '' : self::PROCESS_PATH . rawurlencode($workflowId) . '/';
	}

	/**
	 * @return list<int>
	 */
	private static function normalize(array $userIds): array
	{
		$normalized = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$normalized[$userId] = $userId;
			}
		}

		return array_values($normalized);
	}

	/**
	 * A name given by a person must not carry markup of its own into the text of the messenger, up to the
	 * screen. The messenger turns the entity of a bracket back into the bracket on the way to a client
	 * ({@see \Bitrix\Im\Text::parse()}), so a bracket, written either way, becomes a round one; and it turns
	 * an html link into a bb-code one before that ({@see \Bitrix\Im\Text::convertHtmlToBbCode()}), so an angle
	 * bracket becomes the entity the client shows as the angle bracket itself.
	 */
	private static function neutralized(string $text): string
	{
		return str_replace(
			['[', ']', '&#91;', '&#93;', '<', '>'],
			['(', ')', '(', ')', '&lt;', '&gt;'],
			$text,
		);
	}

	/** The text outside the portal carries no markup at all, so the brackets are simply taken out. */
	private static function withoutBrackets(string $text): string
	{
		return str_replace(['[', ']'], '', $text);
	}
}

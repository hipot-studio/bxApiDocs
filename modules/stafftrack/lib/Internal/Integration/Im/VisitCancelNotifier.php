<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Context\Culture;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Provider\UserProvider;

/**
 * Notifies the logistician about a cancellation or restoration. The text names the visit by its date
 * and links it in the deliveries when it is present. It names the deal when the recipient may read it, the window
 * and the manager. The
 * messages are closures: the messenger renders them in the language of the recipient; the date and the time are in
 * the formats of the culture of the portal.
 *
 * A notification carries no NOTIFY_TAG: the messenger keeps only the latest notification of a tag in the bell of a
 * person, and a cancel followed by a restore of the same visit has to stay two notifications.
 *
 * Without the messenger nothing is sent and the notification counts as done. A failure of the messenger never leaves
 * the notifier: it is logged, and the notification is not counted as sent.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class VisitCancelNotifier
{
	public const MODULE_ID = 'stafftrack';
	public const NOTIFY_EVENT = 'delivery_visit';

	private const EVENT_CANCELLED = 'CANCELLED';
	private const EVENT_REMOVED = 'REMOVED';
	private const EVENT_RESTORED = 'RESTORED';

	private const PAGE_PATH = 'stafftrack/deliveries/';
	private const SUB_TAG_PREFIX = 'STAFFTRACK|DELIVERY_VISIT|';
	private const LINE_BREAK = '[br]';
	private const PLAIN_LINE_BREAK = "\n";

	private const MINUTES_IN_DAY = 1440;
	private const DEFAULT_TIME_FORMAT = 'H:i';
	private const DEFAULT_DAY_MONTH_FORMAT = 'j F';
	private const DEFAULT_LONG_DATE_FORMAT = 'j F Y';

	private readonly DealReader $dealReader;

	public function __construct(?DealReader $dealReader = null)
	{
		$this->dealReader = $dealReader ?? new DealReader();
	}

	/**
	 * Tells the recipient that the manager cancelled the visit.
	 *
	 * @param StoredVisit $visit
	 * @return bool whether the notification is done: sent, or there is no messenger to send it to
	 */
	public function cancelled(int $recipientId, int $managerId, array $visit): bool
	{
		return $this->notify(self::EVENT_CANCELLED, $recipientId, $managerId, $visit);
	}

	/** @param StoredVisit $visit */
	public function removed(int $recipientId, int $managerId, array $visit): bool
	{
		return $this->notify(self::EVENT_REMOVED, $recipientId, $managerId, $visit);
	}

	/**
	 * Tells the recipient that the manager restored the visit.
	 *
	 * @param StoredVisit $visit
	 * @return bool whether the notification is done: sent, or there is no messenger to send it to
	 */
	public function restored(int $recipientId, int $managerId, array $visit): bool
	{
		return $this->notify(self::EVENT_RESTORED, $recipientId, $managerId, $visit);
	}

	protected function isImAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	protected function add(array $fields): bool
	{
		return \CIMNotify::Add($fields) !== false;
	}

	protected function getUserName(int $userId): string
	{
		return UserProvider::getInstance()->getNames([$userId])[$userId] ?? '';
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	protected function logFailure(string $reason): void
	{
		AddMessage2Log(static::class . ' failed: ' . $reason, self::MODULE_ID);
	}

	/**
	 * @param StoredVisit $visit
	 */
	private function notify(string $event, int $recipientId, int $managerId, array $visit): bool
	{
		if ($recipientId <= 0)
		{
			return false;
		}

		if (!$this->isImAvailable())
		{
			return true;
		}

		$visitId = $visit['id'];
		try
		{
			$link = $event === self::EVENT_REMOVED ? null : $this->getSiteDir() . self::PAGE_PATH . '?visit=' . $visitId;
			$deal = $this->readableDealTitle($recipientId, $visit['dealId']);
			$manager = $this->toPlainText($this->getUserName($managerId));

			return $this->add([
				'TO_USER_ID' => $recipientId,
				'FROM_USER_ID' => 0,
				'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
				'NOTIFY_MODULE' => self::MODULE_ID,
				'NOTIFY_EVENT' => self::NOTIFY_EVENT,
				'NOTIFY_SUB_TAG' => self::SUB_TAG_PREFIX . $visitId . '|' . $recipientId,
				...($link === null ? [] : ['NOTIFY_LINK' => $link]),
				'NOTIFY_MESSAGE' => fn (?string $languageId = null): string => $this->render(
					$event,
					$visit,
					$deal,
					$manager,
					$link === null ? '' : '[url=' . $link . ']',
					$link === null ? '' : '[/url]',
					self::LINE_BREAK,
					$languageId,
				),
				'NOTIFY_MESSAGE_OUT' => fn (?string $languageId = null): string => $this->render(
					$event,
					$visit,
					$deal,
					$manager,
					'',
					'',
					self::PLAIN_LINE_BREAK,
					$languageId,
				),
			]);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure(
				'the notification of visit ' . $visitId . ' for user ' . $recipientId . ': '
					. $this->describeThrowable($exception)
			);

			return false;
		}
	}

	/**
	 * The title of the deal as the recipient may read it; null for a deal he may not read or one that is gone.
	 */
	private function readableDealTitle(int $recipientId, int $dealId): ?string
	{
		$deal = $this->dealReader->byIds($recipientId, [$dealId])[$dealId] ?? null;
		if ($deal === null || $deal['restricted'] || $deal['title'] === null || $deal['title'] === '')
		{
			return null;
		}

		return $this->toPlainText($deal['title']);
	}

	/**
	 * The lines of the text: the event with the date and the deal, the window if the visit has one, the manager if
	 * his name is known. The link opens and closes around the word of the visit.
	 *
	 * @param StoredVisit $visit
	 */
	private function render(
		string $event,
		array $visit,
		?string $deal,
		string $manager,
		string $linkOpen,
		string $linkClose,
		string $lineBreak,
		?string $languageId,
	): string
	{
		$replacements = [
			'[visit_link]' => $linkOpen,
			'[/visit_link]' => $linkClose,
			'#DATE#' => $this->formatDate($visit['date'], $languageId),
		];
		$code = 'STAFFTRACK_DELIVERY_VISIT_NOTIFY_' . $event;
		if ($deal === null)
		{
			$code .= '_NO_DEAL';
		}
		else
		{
			$replacements['#DEAL#'] = $deal;
		}

		$lines = [(string)Loc::getMessage($code, $replacements, $languageId)];

		$window = $this->renderWindow($visit['windowFrom'], $visit['windowTo'], $languageId);
		if ($window !== null)
		{
			$lines[] = $window;
		}

		if ($manager !== '')
		{
			$lines[] = (string)Loc::getMessage(
				'STAFFTRACK_DELIVERY_VISIT_NOTIFY_MANAGER',
				['#MANAGER#' => $manager],
				$languageId,
			);
		}

		return implode($lineBreak, $lines);
	}

	private function renderWindow(?int $from, ?int $to, ?string $languageId): ?string
	{
		$from = $from === null ? null : $this->formatMinutes($from, $languageId);
		$to = $to === null ? null : $this->formatMinutes($to, $languageId);

		return match (true)
		{
			$from !== null && $to !== null => (string)Loc::getMessage(
				'STAFFTRACK_DELIVERY_VISIT_NOTIFY_WINDOW',
				['#TIME_FROM#' => $from, '#TIME_TO#' => $to],
				$languageId,
			),
			$from !== null => (string)Loc::getMessage(
				'STAFFTRACK_DELIVERY_VISIT_NOTIFY_WINDOW_FROM',
				['#TIME_FROM#' => $from],
				$languageId,
			),
			$to !== null => (string)Loc::getMessage(
				'STAFFTRACK_DELIVERY_VISIT_NOTIFY_WINDOW_TO',
				['#TIME_TO#' => $to],
				$languageId,
			),
			default => null,
		};
	}

	/**
	 * The date in the day-and-month format of the culture, a year other than this one written out.
	 */
	private function formatDate(Date $date, ?string $languageId): string
	{
		$culture = $this->getCulture();
		$format = $date->format('Y') === date('Y')
			? ($culture?->getDayMonthFormat() ?: self::DEFAULT_DAY_MONTH_FORMAT)
			: ($culture?->getLongDateFormat() ?: self::DEFAULT_LONG_DATE_FORMAT)
		;

		return (string)FormatDate((string)$format, $date->getTimestamp(), false, $languageId);
	}

	/**
	 * The time of a minute of the day (0-1440) in the short time format of the culture; null for another value.
	 */
	private function formatMinutes(int $minutes, ?string $languageId): ?string
	{
		if ($minutes < 0 || $minutes > self::MINUTES_IN_DAY)
		{
			return null;
		}

		$format = (string)($this->getCulture()?->getShortTimeFormat() ?: self::DEFAULT_TIME_FORMAT);
		if ($minutes === self::MINUTES_IN_DAY)
		{
			// the end of the day stays 24:00 in a 24-hour format, a 12-hour one shows the midnight
			$format = (string)preg_replace('/(?<!\\\\)[HG]/', '\\\\2\\\\4', $format);
		}

		$timestamp = mktime(intdiv($minutes, 60) % 24, $minutes % 60, 0, 1, 1, 2000);

		return (string)FormatDate($format, $timestamp, false, $languageId);
	}

	private function getCulture(): ?Culture
	{
		return Application::getInstance()->getContext()?->getCulture();
	}

	/**
	 * A name or a title goes into the text as the person typed it, and the messenger reads the text as markup: angle
	 * brackets make tags, and square ones make its codes of links, pictures and mentions. The brackets of the value
	 * become look-alike ones, as in {@see OfficeAccessNotifier}; a reference to a bracket is escaped once more.
	 */
	private function toPlainText(string $value): string
	{
		return str_replace(
			['<', '>', '[', ']', '&lt;', '&gt;', '&#91;', '&#93;'],
			['‹', '›', '［', '］', '&amp;lt;', '&amp;gt;', '&amp;#91;', '&amp;#93;'],
			$value,
		);
	}

	/**
	 * The class of a failure and the frame it was raised in, never its message: a failure of the storage carries the
	 * query, and the query carries the text of the notification.
	 */
	private function describeThrowable(\Throwable $exception): string
	{
		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}
}

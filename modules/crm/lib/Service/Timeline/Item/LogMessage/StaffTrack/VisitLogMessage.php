<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack;

use Bitrix\Crm\Service\Timeline\Item\Activity\StaffTrack\VisitValueFormatter;
use Bitrix\Crm\Service\Timeline\Item\LogMessage;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ValueChange;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ValueChangeItem;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;

/**
 * History entry about a delivery visit of the stafftrack module.
 *
 * SETTINGS of the entry: visitId - the visit, data - the event data (contract VISIT-EVENTS of stafftrack,
 * for the completion by the manager - {result: success|failed}), snapshot - the visit after the event
 * (contract VISIT-SNAPSHOT; date, windowFrom and windowTo are read here). The author is the event author.
 *
 * All phrases live in the language file of this class, subclasses get them through message().
 */
abstract class VisitLogMessage extends LogMessage
{
	abstract protected function getTitleCode(): string;

	abstract protected function buildContentBlocks(): array;

	public function getTitle(): ?string
	{
		return $this->message($this->getTitleCode());
	}

	public function getContentBlocks(): ?array
	{
		$blocks = $this->buildContentBlocks();

		return empty($blocks) ? null : $blocks;
	}

	protected function getData(): array
	{
		$data = $this->getModel()->getSettings()['data'] ?? [];

		return is_array($data) ? $data : [];
	}

	protected function getSnapshot(): array
	{
		$snapshot = $this->getModel()->getSettings()['snapshot'] ?? [];

		return is_array($snapshot) ? $snapshot : [];
	}

	protected function message(string $code, array $replace = []): ?string
	{
		return Loc::getMessage('CRM_TIMELINE_LOG_STAFFTRACK_VISIT_' . $code, $replace);
	}

	protected function createText(?string $value): ?Text
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		return (new Text())
			->setValue($value)
			->setColor(Text::COLOR_BASE_90)
		;
	}

	protected function createValueChange(?string $from, ?string $to): ?ValueChange
	{
		if ($from === null && $to === null)
		{
			return null;
		}

		return (new ValueChange())
			->setFrom($from === null ? null : (new ValueChangeItem())->setPillText($from))
			->setTo($to === null ? null : (new ValueChangeItem())->setPillText($to))
		;
	}

	/**
	 * A visit date in the 'Y-m-d' form, shown in the date format of the current culture.
	 */
	protected function formatDate(mixed $value): ?string
	{
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		try
		{
			return (new Date($value, 'Y-m-d'))->toString();
		}
		catch (\Throwable)
		{
			return $value;
		}
	}

	/**
	 * A window of the data of an event ('HH:MM', contract of the snapshot) in the time format of the culture.
	 */
	protected function formatWindow(mixed $from, mixed $to): ?string
	{
		$from = VisitValueFormatter::clockTimeAsTime($from);
		$to = VisitValueFormatter::clockTimeAsTime($to);
		if ($from === null || $to === null)
		{
			return $from ?? $to;
		}

		return $this->message('WINDOW', ['#TIME_FROM#' => $from, '#TIME_TO#' => $to]);
	}

	protected function formatDateAndWindow(mixed $date, mixed $windowFrom, mixed $windowTo): ?string
	{
		$date = $this->formatDate($date);
		$window = $this->formatWindow($windowFrom, $windowTo);
		if ($date === null || $window === null)
		{
			return $date ?? $window;
		}

		return $this->message('DATE_AND_WINDOW', ['#DATE#' => $date, '#WINDOW#' => $window]);
	}

	protected function formatUserName(mixed $userId): ?string
	{
		$userId = (int)$userId;
		if ($userId <= 0)
		{
			return null;
		}

		$name = $this->getUserData($userId)['FORMATTED_NAME'] ?? null;

		return is_string($name) && $name !== '' ? $name : null;
	}

	protected function formatMarkStatus(mixed $status, mixed $reason): ?string
	{
		$statusText = match ($status)
		{
			'delivered' => $this->message('STATUS_DELIVERED'),
			'not_delivered' => $this->message('STATUS_NOT_DELIVERED'),
			default => null,
		};
		if ($statusText === null)
		{
			return null;
		}

		$reason = is_string($reason) ? trim($reason) : '';
		if ($reason === '')
		{
			return $statusText;
		}

		return $this->message('STATUS_WITH_REASON', ['#STATUS#' => $statusText, '#REASON#' => $reason]);
	}

	protected function formatCompletionResult(mixed $result): ?string
	{
		return match ($result)
		{
			'success' => $this->message('RESULT_SUCCESS'),
			'failed' => $this->message('RESULT_FAILED'),
			default => null,
		};
	}

	protected function formatRemovedFromDate(mixed $date): ?string
	{
		$date = $this->formatDate($date);

		return $date === null ? null : $this->message('REMOVED_FROM_DATE', ['#DATE#' => $date]);
	}

	protected function formatNewAddress(mixed $address): ?string
	{
		if (!is_string($address) || trim($address) === '')
		{
			return null;
		}

		return $this->message('CHANGED_ADDRESS', ['#ADDRESS#' => $address]);
	}

	protected function getChangedProductsText(): ?string
	{
		return $this->message('CHANGED_PRODUCTS');
	}

	protected function getChangedCommentText(): ?string
	{
		return $this->message('CHANGED_COMMENT');
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Notifications\Analytics;

use Bitrix\Booking\Internals\Integration\Voximplant\CallResultCode;
use Bitrix\Booking\Internals\Service\Notifications\Entity\BookingMessage;
use Bitrix\Main\Analytics\AnalyticsEvent;

class AiCallAnalytics
{
	private const ANALYTICS_EVENT = 'call_parsing_booking';
	private const ANALYTICS_TOOL = 'booking';
	private const ANALYTICS_CATEGORY = 'ai_operations';
	private const CALL_RESULT_CODE_PREFIX = 'code_';
	private const UNKNOWN_CALL_RESULT_CODE = 'unknown';

	public function sendSuccess(BookingMessage $bookingMessage): void
	{
		$this->send($bookingMessage, AnalyticsEvent::STATUS_SUCCESS);
	}

	public function sendError(BookingMessage $bookingMessage, string|null $callResultCode): void
	{
		$this->send(
			$bookingMessage,
			AnalyticsEvent::STATUS_ERROR,
			$this->formatCallResultCode($callResultCode),
		);
	}

	private function send(
		BookingMessage $bookingMessage,
		string $status,
		string|null $formattedCallResultCode = null,
	): void
	{
		$notificationType = $bookingMessage->getNotificationType();
		if ($notificationType === null)
		{
			return;
		}

		$event = (new AnalyticsEvent(
			self::ANALYTICS_EVENT,
			self::ANALYTICS_TOOL,
			self::ANALYTICS_CATEGORY,
		))
			->setType($notificationType->value)
			->setStatus($status)
		;

		if ($formattedCallResultCode !== null)
		{
			$event->setP2($formattedCallResultCode);
		}

		$this->sendEvent($event);
	}

	private function formatCallResultCode(string|null $callResultCode): string
	{
		$code = CallResultCode::isKnown($callResultCode)
			? $callResultCode
			: self::UNKNOWN_CALL_RESULT_CODE
		;

		return self::CALL_RESULT_CODE_PREFIX . $code;
	}

	protected function sendEvent(AnalyticsEvent $event): void
	{
		$event->send();
	}
}

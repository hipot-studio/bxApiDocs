<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services\UninstallForm;

use Bitrix\Main\Application;
use Bitrix\Market\Internal\Services\AiSearch\SearchTelemetrySender;
use Bitrix\Market\Internal\Services\AiSearch\Visitor;
use Bitrix\Market\Internal\Services\UninstallForm\Enum\RemovalEventType;
use Bitrix\Market\Rest\Actions;
use Bitrix\Market\Rest\Transport;

final class RemovalEventSender
{
	private const SOURCE = 'app_removal';

	public function sendSimilarBlockShown(string $seedAppCode, array $shownAppCodes, Visitor $visitor): void
	{
		$this->send(
			RemovalEventType::SimilarBlockShown,
			$seedAppCode,
			$visitor->getVisitorId(),
			$visitor->getSearchSessionId(),
			[
				'source' => self::SOURCE,
				'shown_app_codes' => $shownAppCodes,
			],
		);
	}

	public function sendSimilarAppClicked(string $seedAppCode, string $appCode, int $position, Visitor $visitor): void
	{
		$this->send(
			RemovalEventType::SimilarAppClicked,
			$seedAppCode,
			$visitor->getVisitorId(),
			$visitor->getSearchSessionId(),
			[
				'source' => self::SOURCE,
				'app_code' => $appCode,
				'position' => $position,
			],
		);
	}

	public function sendRemovalReason(
		string $seedAppCode,
		string $reasonCode,
		string $reasonText,
		string $visitorId,
		string $searchSessionId,
	): void
	{
		$fields = ['reason_code' => $reasonCode];
		if ($reasonText !== '')
		{
			$fields['reason_text'] = $reasonText;
		}

		$this->send(RemovalEventType::AppRemovalReason, $seedAppCode, $visitorId, $searchSessionId, $fields);
	}

	private function send(
		RemovalEventType $eventType,
		string $seedAppCode,
		string $visitorId,
		string $searchSessionId,
		array $fields,
	): void
	{
		$params = [
			'event_type' => $eventType->value,
			'payload' => [
				'visitor_id' => $visitorId,
				'search_session_id' => $searchSessionId,
				'seed_app_code' => $seedAppCode,
				...$fields,
			],
		];

		Application::getInstance()->addBackgroundJob(static function () use ($params): void {
			try
			{
				Transport::instance()->batch(
					[Actions::METHOD_AI_SEARCH_EVENT => [Actions::METHOD_AI_SEARCH_EVENT, $params]],
					SearchTelemetrySender::EVENT_SOCKET_TIMEOUT,
					SearchTelemetrySender::EVENT_STREAM_TIMEOUT,
				);
			}
			catch (\Throwable)
			{
			}
		});
	}
}

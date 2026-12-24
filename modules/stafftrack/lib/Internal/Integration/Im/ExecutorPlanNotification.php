<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorPlanPublisher;

final class ExecutorPlanNotification
{
	/** @param (\Closure(array<string, mixed>): bool)|null $add */
	public function __construct(private readonly ?\Closure $add = null)
	{
	}

	public function send(int $actorId, string $date, int $revision, string $kind, int $count): bool
	{
		$send = $this->add;
		$localizeForRecipient = null;
		if ($send === null)
		{
			if (!Loader::includeModule('im'))
			{
				return true;
			}

			$send = ['CIMNotify', 'Add'];
			$localizeForRecipient = ['CIMNotify', 'getTextMessageByLang'];
			if (!is_callable($send) || !is_callable($localizeForRecipient))
			{
				return false;
			}
		}

		$link = '/stafftrack/my-visits/?date=' . $date;
		$tag = implode('|', ['STAFFTRACK', 'EXECUTOR_PLAN', $actorId, $date, $revision, $kind]);
		$languageId = $localizeForRecipient === null
			? null
			: $localizeForRecipient($actorId, static fn (?string $language = null): ?string => $language)
		;
		$title = $kind === ExecutorPlanPublisher::KIND_ISSUED
			? Loc::getMessage('STAFFTRACK_EXECUTOR_PLAN_ISSUED', null, $languageId)
			: Loc::getMessage('STAFFTRACK_EXECUTOR_PLAN_CHANGED', null, $languageId)
		;
		$culture = Application::getInstance()->getContext()?->getCulture();
		$formattedCount = $culture === null
			? (string)$count
			: number_format($count, 0, $culture->getNumberDecimalSeparator(), $culture->getNumberThousandsSeparator())
		;
		$body = (string)Loc::getMessagePlural(
			'STAFFTRACK_EXECUTOR_PLAN_SUMMARY',
			$count,
			['#DATE#' => (new Date($date, 'Y-m-d'))->toString($culture), '#COUNT#' => $formattedCount],
			$languageId,
		);
		$title = (string)$title;
		$message = $title . "\n" . $body;
		$payload = ['date' => $date, 'count' => $count, 'url' => $link];
		$fields = [
			'TO_USER_ID' => $actorId,
			'FROM_USER_ID' => 0,
			'NOTIFY_TYPE' => defined('IM_NOTIFY_SYSTEM') ? IM_NOTIFY_SYSTEM : 4,
			'NOTIFY_MODULE' => VisitCancelNotifier::MODULE_ID,
			'NOTIFY_EVENT' => VisitCancelNotifier::NOTIFY_EVENT,
			'NOTIFY_TAG' => $tag,
			'NOTIFY_MESSAGE' => $message,
			'PUSH_MESSAGE' => $message,
			'PUSH_PARAMS' => $payload + [
				'command' => 'CommonMobilePushEvent',
				'message' => Json::encode([
					'id' => hash('sha256', $tag),
					'type' => 'stafftrack:executor-plan',
					'title' => $title,
					'body' => $body,
					'payload' => $payload,
					'imageUrl' => null,
				]),
			],
		];

		// An explicit false from CIMNotify::Add occurs before it enqueues the push.
		// A thrown exception does not establish whether the push was enqueued.
		return $send($fields) !== false;
	}
}

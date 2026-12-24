<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Analytics\Voice;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Web\Json;

class VoiceAnalyticsService
{
	public const REQUEST_SOURCE = 'voiceMessage';
	public const SOURCE_MESSAGE_ID_KEY = 'voiceMessageId';
	private const PROPERTY_KEYS = [
		'provider' => 'provider',
		'web_search' => 'webSearch',
		'agent_mode' => 'agentMode',
		'role_mode' => 'roleMode',
		'role' => 'role',
		'reasoning' => 'reasoning',
		'chat_type' => 'chatType',
		'mcp' => 'mcp',
		'mcp_count' => 'mcpCount',
		'mcp_server' => 'mcpServer',
		'origin' => 'origin',
		'requestSource' => 'requestSource',
	];

	public function __construct(private readonly AnalyticsService $analyticsService)
	{
	}

	/** Call only for a newly claimed start. Transport failure must not reopen the transition. */
	public function sendStart(VoiceAnalyticsContext $context): void
	{
		if (!$context->toArray()['startClaimed'] || $context->getTerminal() !== null)
		{
			return;
		}

		$this->send($context, 'start_transcript', '', null);
	}

	/** Uses the claimed terminal snapshot, including a fallback retained in the placeholder. */
	public function sendTerminal(VoiceAnalyticsContext $context): void
	{
		$terminal = $context->getTerminal();
		if ($terminal === null)
		{
			return;
		}

		$this->send($context, $terminal['event'], $terminal['status'], $context->getTranscribeMs());
	}

	/** Reports a separately claimed diagnostic without changing the original terminal snapshot. */
	public function sendLate(VoiceAnalyticsContext $context, int $atMs): void
	{
		if ($context->getTerminal() === null || $atMs < $context->startedAtMs)
		{
			return;
		}

		$this->send($context, 'finish_transcript', 'error_late', $context->getTranscribeMs());
	}

	public function getAgentChatAnalytics(VoiceAnalyticsContext $context): array
	{
		$analytics = $context->chatAnalytics;
		$analytics['properties']['requestSource'] = self::REQUEST_SOURCE;
		$analytics[self::SOURCE_MESSAGE_ID_KEY] = $context->messageId;

		return $analytics;
	}

	public static function normalizeProvider(?string $provider): string
	{
		$provider = trim((string)$provider);
		if ($provider === '' || strlen($provider) > 128 || preg_match('/^[a-zA-Z0-9_.-]+$/D', $provider) !== 1)
		{
			return 'unknown';
		}
		$provider = (new Converter(Converter::TO_CAMEL | Converter::LC_FIRST))->process($provider);
		$provider = str_replace('_', '', $provider);

		return $provider === '' ? 'unknown' : $provider;
	}

	private function send(VoiceAnalyticsContext $context, string $name, string $status, ?int $transcribeMs): void
	{
		try
		{
			$event = new AnalyticsEvent($name, 'ai', 'audio_operations');
			$event
				->setStatus($status)
				->setUserId($context->userId)
				->setSection($context->chatAnalytics['section'] ?? 'unknown')
				->setP2('provider_' . self::normalizeProvider($context->provider))
				->setP3('messageId_' . $context->messageId)
				->setP5('chatId_' . $context->chatId)
			;
			if (isset($context->chatAnalytics['subSection']))
			{
				$event->setSubSection($context->chatAnalytics['subSection']);
			}
			$properties = [];
			foreach (self::PROPERTY_KEYS as $source => $target)
			{
				if (array_key_exists($source, $context->chatAnalytics['properties']))
				{
					$properties[$target] = $context->chatAnalytics['properties'][$source];
				}
			}
			$properties['filesCount'] = $context->getFilesCount();
			if ($transcribeMs !== null)
			{
				$properties['transcribeMs'] = $transcribeMs;
				$type = $context->getLaunchType();
				if ($type !== '')
				{
					$event->setType($type);
				}
			}
			$event->setP4(str_replace('_', '\\u005f', Json::encode($properties)));
			$this->analyticsService->sendPreparedEvent($event);
		}
		catch (\Throwable)
		{
			// Best effort telemetry must not interrupt the accepted user turn.
		}
	}
}

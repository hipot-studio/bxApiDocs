<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Analytics\Voice;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;

/** All lifecycle mutations run under the turn's existing pending lock. */
class VoiceAnalyticsLifecycle
{
	public function __construct(
		private readonly MessageParamsRepository $params,
		private readonly AnalyticsService $analytics,
		private readonly VoiceAnalyticsService $voiceAnalytics,
	)
	{
	}

	public function prepare(
		MessageDto $message,
		string $contextId,
		array $attachments,
		string $provider,
	): ?VoiceAnalyticsContext
	{
		try
		{
			$files = [];
			$ready = [];
			foreach ($attachments as $attachment)
			{
				$fileId = (int)($attachment['source_file_id'] ?? 0);
				if ($fileId <= 0 || ($attachment['is_voice_note'] ?? false) !== true)
				{
					continue;
				}
				$files[$fileId] = $fileId;
				if (trim((string)($attachment['transcription'] ?? '')) !== '')
				{
					$ready[$fileId] = $fileId;
				}
			}
			$context = VoiceAnalyticsContext::create([
				'contextId' => $contextId,
				'messageId' => $message->id,
				'chatId' => $message->chatId,
				'userId' => $message->authorId,
				'startedAtMs' => (int)round(microtime(true) * 1000),
				'provider' => VoiceAnalyticsService::normalizeProvider($provider),
				'chatAnalytics' => $this->analytics->createVoiceChatAnalytics($message),
			], array_values($files));
			foreach ($ready as $fileId)
			{
				$context = $context?->withLaunchKind($fileId, 'ready')?->withResultConsumed($fileId);
			}

			return $context;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function accept(array $session, VoiceAnalyticsContext $context): ?VoiceAnalyticsContext
	{
		try
		{
			(new VoiceAnalyticsContextRepository($this->params))->initialize($context);

			return $this->change($session, static fn($current) => $current->withStartClaimed());
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function recordLaunch(array $session, int $fileId, string $kind): void
	{
		$this->change($session, static fn($context) => $context->withLaunchKind($fileId, $kind));
	}

	public function consumeResult(array $session, int $fileId): void
	{
		$this->change($session, static fn($context) => $context->withResultConsumed($fileId));
	}

	public function finish(array $session, string $status): ?VoiceAnalyticsContext
	{
		return $this->change($session, static fn($context) => $context->withTerminal(
			'finish_transcript', $status, max($context->startedAtMs, (int)round(microtime(true) * 1000)),
		));
	}

	public function cancel(array $session): ?VoiceAnalyticsContext
	{
		return $this->change($session, static fn($context) => $context->withTerminal(
			'cancel_transcript', '', max($context->startedAtMs, (int)round(microtime(true) * 1000)),
		));
	}

	public function getSource(int $messageId, int $chatId): ?VoiceAnalyticsContext
	{
		return $this->attempt(function () use ($messageId, $chatId) {
			$context = (new VoiceAnalyticsContextRepository($this->params))->get($messageId);

			return $context?->chatId === $chatId && $context->chatAnalytics['chatType'] === 'private' ? $context : null;
		});
	}

	public function recordLate(int $messageId, int $chatId, int $fileId, ?bool $agentQueue): void
	{
		$this->attempt(function () use ($messageId, $chatId, $fileId, $agentQueue) {
			$context = $this->getSource($messageId, $chatId);
			$file = $context?->getFile($fileId);
			if ($file === null || $agentQueue === false
				|| ($agentQueue !== true && $file['launchKind'] !== 'new_job'))
			{
				return;
			}
			$claimed = (new VoiceAnalyticsContextRepository($this->params))
				->claimLateFile($messageId, $context->contextId, $fileId)
			;
			if ($claimed !== null)
			{
				$this->voiceAnalytics->sendLate($claimed, max($claimed->startedAtMs, (int)round(microtime(true) * 1000)));
			}
		});
	}

	public function sendStart(?VoiceAnalyticsContext $context): void
	{
		if ($context !== null)
		{
			$this->voiceAnalytics->sendStart($context);
		}
	}

	public function sendTerminal(?VoiceAnalyticsContext $context): void
	{
		if ($context !== null)
		{
			$this->voiceAnalytics->sendTerminal($context);
		}
	}

	public function get(array $session): ?VoiceAnalyticsContext
	{
		return $this->attempt(fn() => $this->getFromSourceParams(
			$session, $this->params->getMessageParamsStrict((int)$session['messageId']),
		));
	}

	/** Read-only resolution reuses a source snapshot already read strictly by the analytics service. */
	public function getFromSourceParams(array $session, array $sourceParams): ?VoiceAnalyticsContext
	{
		return $this->attempt(function () use ($session, $sourceParams) {
			// Both copies must be readable: an unavailable advanced copy cannot release ownership.
			$source = VoiceAnalyticsContext::fromArray($sourceParams[VoiceAnalyticsContext::PARAM_NAME] ?? null);
			$fallbackParams = $this->params->getMessageParamsStrict((int)$session['agentMessageId']);
			$fallback = VoiceTranscriptionStateDto::fromArray(
				$fallbackParams[VoiceTranscriptionStateDto::PARAM_NAME] ?? null,
			)?->analyticsContext;
			$contexts = array_filter([$source, $fallback], static fn($context) => $context instanceof VoiceAnalyticsContext
				&& $context->contextId === $session['contextId']
				&& $context->chatId === (int)$session['chatId']
				&& $context->messageId === (int)$session['messageId']
				&& (!isset($session['userId']) || $context->userId === (int)$session['userId']));
			usort($contexts, fn($left, $right) => $this->progress($right) <=> $this->progress($left));

			return $contexts[0] ?? null;
		});
	}

	private function change(array $session, callable $transition): ?VoiceAnalyticsContext
	{
		return $this->attempt(function () use ($session, $transition) {
			$context = $this->get($session);
			$next = $context === null ? null : $transition($context);
			if ($next === null)
			{
				return null;
			}
			$sourceSaved = $this->attempt(fn() => $this->params->transitionParam(
				(int)$session['messageId'], null, VoiceAnalyticsContext::PARAM_NAME,
				function ($value) use ($context, $next): ?array {
					$current = VoiceAnalyticsContext::fromArray($value);
					if ($current === null || $current->contextId !== $context->contextId
						|| $this->progress($current) > $this->progress($context))
					{
						return null;
					}

					return ['value' => $next->toArray(), 'result' => true];
				},
			));
			$fallbackSaved = $this->attempt(fn() => $this->params->transitionParam(
				(int)$session['agentMessageId'], null, VoiceTranscriptionStateDto::PARAM_NAME,
				function ($value) use ($context, $next): ?array {
					$state = VoiceTranscriptionStateDto::fromArray($value);
					if ($state?->analyticsContext !== null
						&& $this->progress($state->analyticsContext) > $this->progress($context))
					{
						return null;
					}
					$updated = $state?->withAnalyticsContext($next);

					return $updated === null ? null : ['value' => $updated->toArray(), 'result' => true];
				},
			));

			return $sourceSaved === true || $fallbackSaved === true ? $next : null;
		});
	}

	/** Every accepted transition adds a flag; neither copy can move backwards under the pending lock. */
	private function progress(VoiceAnalyticsContext $context): int
	{
		$data = $context->toArray();
		$progress = (int)$data['startClaimed'] + (int)($context->getTerminal() !== null);
		foreach ($data['files'] as $file)
		{
			$progress += (int)($file['launchKind'] !== null) + (int)$file['resultConsumed'] + (int)$file['lateClaimed'];
		}

		return $progress;
	}

	private function attempt(callable $operation): mixed
	{
		try
		{
			return $operation();
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}

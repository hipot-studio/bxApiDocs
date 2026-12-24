<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Analytics\Voice;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;

class VoiceAnalyticsContextRepository
{
	public function __construct(private readonly MessageParamsRepository $messageParamsRepository)
	{
	}

	public function get(int $messageId): ?VoiceAnalyticsContext
	{
		$context = VoiceAnalyticsContext::fromArray(
			$this->messageParamsRepository->getMessageParamsStrict($messageId)[VoiceAnalyticsContext::PARAM_NAME] ?? null,
		);

		return $context?->messageId === $messageId ? $context : null;
	}

	/** Initialization never replaces a source snapshot, including a corrupt non-null value. */
	public function initialize(VoiceAnalyticsContext $context): ?VoiceAnalyticsContext
	{
		return $this->messageParamsRepository->transitionParam(
			$context->messageId,
			$context->chatId,
			VoiceAnalyticsContext::PARAM_NAME,
			static fn($current) => $current === null
				? ['value' => $context->toArray(), 'result' => $context]
				: null,
		);
	}

	public function recordLaunchKind(int $messageId, string $contextId, int $fileId, string $kind): ?VoiceAnalyticsContext
	{
		return $this->transition($messageId, $contextId, static fn($context) => $context->withLaunchKind($fileId, $kind));
	}

	public function claimStart(int $messageId, string $contextId): ?VoiceAnalyticsContext
	{
		return $this->transition($messageId, $contextId, static fn($context) => $context->withStartClaimed());
	}

	public function claimTerminal(
		int $messageId,
		string $contextId,
		string $event,
		string $status,
		int $atMs,
	): ?VoiceAnalyticsContext
	{
		return $this->transition(
			$messageId, $contextId, static fn($context) => $context->withTerminal($event, $status, $atMs),
		);
	}

	public function claimLateFile(int $messageId, string $contextId, int $fileId): ?VoiceAnalyticsContext
	{
		return $this->transition($messageId, $contextId, static fn($context) => $context->withLateFileClaimed($fileId));
	}

	private function transition(int $messageId, string $contextId, callable $transition): ?VoiceAnalyticsContext
	{
		return $this->messageParamsRepository->transitionParam(
			$messageId,
			null,
			VoiceAnalyticsContext::PARAM_NAME,
			static function ($current) use ($messageId, $contextId, $transition): ?array {
				$context = VoiceAnalyticsContext::fromArray($current);
				if ($context === null || $context->contextId !== $contextId || $context->messageId !== $messageId)
				{
					return null;
				}
				$next = $transition($context);

				return $next === null ? null : ['value' => $next->toArray(), 'result' => $next];
			},
		);
	}
}

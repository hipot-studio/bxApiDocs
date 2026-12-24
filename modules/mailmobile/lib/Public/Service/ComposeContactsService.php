<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Public\Service;

use Bitrix\MailMobile\Internal\Integration\Mail\ComposeCapabilities;
use Bitrix\MailMobile\Internal\Integration\Mail\ComposeRead;

class ComposeContactsService
{
	private readonly ComposeCapabilities $capabilities;

	public function __construct(
		private readonly ?MailSenderService $mailSenderService = null,
		?ComposeCapabilities $capabilities = null,
	)
	{
		$this->capabilities = $capabilities ?? new ComposeCapabilities();
	}

	/**
	 * The optional context is ready data from the public mail compose API in the same PHP request.
	 *
	 * @param array{senders: array, signatureContext: array|null}|null $senderContext
	 */
	public function get(int $userId, ?array $senderContext = null): array
	{
		$senders = $senderContext !== null
			? $senderContext['senders']
			: ($this->mailSenderService ?? new MailSenderService())->getSenderList($userId)
		;

		return ['senders' => $senders] + $this->prepareCapabilities($userId);
	}

	public function prepareSnapshot(int $userId, ?array $senderSnapshot = null): array
	{
		if ($userId <= 0)
		{
			throw new \InvalidArgumentException('Invalid contacts snapshot owner.');
		}
		if (static::class !== self::class)
		{
			$context = $senderSnapshot === null ? null : self::materializeSenderContext($userId, $senderSnapshot);

			return ['mode' => 'ready', 'ready' => $this->get($userId, $context)];
		}
		$external = $senderSnapshot !== null && array_key_exists('signatureSnapshot', $senderSnapshot);
		$prepared = $senderSnapshot === null
			? ($this->mailSenderService ?? new MailSenderService())->prepareSnapshot($userId)
			: ['mode' => 'snapshot', 'snapshot' => $senderSnapshot];
		$capabilities = $this->prepareCapabilities($userId);
		$snapshot = [
			'version' => 1,
			'ownerId' => $userId,
			'capabilities' => $capabilities,
			'senderSnapshot' => $external ? null : ($prepared['snapshot'] ?? null),
		];
		if ($prepared['mode'] === 'snapshot')
		{
			try
			{
				if ($senderSnapshot !== null && (($senderSnapshot['version'] ?? null) !== 1
					|| ($senderSnapshot['ownerId'] ?? null) !== $userId))
				{
					throw new \InvalidArgumentException('Invalid supplied sender snapshot owner or version.');
				}
				if ($senderSnapshot !== null)
				{
					self::copySnapshot($senderSnapshot);
				}
				$snapshot = self::copySnapshot($snapshot);
				self::assertSnapshot($userId, $snapshot);

				return ['mode' => 'snapshot', 'snapshot' => $snapshot];
			}
			catch (\InvalidArgumentException)
			{
			}
		}
		$context = $prepared['mode'] === 'ready'
			? ['senders' => $prepared['ready'], 'signatureContext' => null]
			: self::materializeSenderContext($userId, $prepared['snapshot']);

		return [
			'mode' => 'ready',
			'ready' => ['senders' => $context['senders']] + $capabilities,
			'senderContext' => $context,
		];
	}

	public static function materializeSnapshot(int $userId, array $snapshot, ?array $senderContext = null): array
	{
		self::assertSnapshot($userId, $snapshot);
		if ($snapshot['senderSnapshot'] === null && $senderContext === null)
		{
			throw new \InvalidArgumentException('A prepared sender context is required.');
		}
		$senders = $snapshot['senderSnapshot'] === null
			? $senderContext['senders']
			: MailSenderService::materializeSnapshot($userId, $snapshot['senderSnapshot']);

		return ['senders' => $senders] + $snapshot['capabilities'];
	}

	private static function materializeSenderContext(int $userId, array $snapshot): array
	{
		if (array_key_exists('signatureSnapshot', $snapshot))
		{
			return ComposeRead::materializeSnapshot($userId, $snapshot)->getData();
		}

		return ['senders' => MailSenderService::materializeSnapshot($userId, $snapshot), 'signatureContext' => null];
	}

	private static function assertSnapshot(int $userId, array $snapshot): void
	{
		if ($userId <= 0 || ($snapshot['version'] ?? null) !== 1 || ($snapshot['ownerId'] ?? null) !== $userId
			|| !is_array($snapshot['capabilities'] ?? null) || !array_key_exists('senderSnapshot', $snapshot)
			|| ($snapshot['senderSnapshot'] !== null && (!is_array($snapshot['senderSnapshot'])
				|| ($snapshot['senderSnapshot']['version'] ?? null) !== 1
				|| ($snapshot['senderSnapshot']['ownerId'] ?? null) !== $userId)))
		{
			throw new \InvalidArgumentException('Invalid contacts snapshot owner, version or shape.');
		}
		self::copySnapshot($snapshot);
	}

	private static function copySnapshot(array $source, int $depth = 0): array
	{
		if ($depth > 64)
		{
			throw new \InvalidArgumentException('Invalid contacts snapshot depth.');
		}
		$copy = [];
		foreach ($source as $key => $value)
		{
			if (\ReflectionReference::fromArrayElement($source, $key) !== null
				|| (!is_scalar($value) && $value !== null && !is_array($value)))
			{
				throw new \InvalidArgumentException('Invalid contacts snapshot value.');
			}
			$copy[$key] = is_array($value) ? self::copySnapshot($value, $depth + 1) : $value;
		}

		return $copy;
	}

	private function prepareCapabilities(int $userId): array
	{
		$mailTemplatesEnabled = $this->isMailTemplatesEnabled();

		return [
			'mailTemplatesEnabled' => $mailTemplatesEnabled,
			'mailTemplateSaveAvailable' => $mailTemplatesEnabled && $this->isMailTemplateSaveAvailable($userId),
			'mailTemplateManagePath' => $mailTemplatesEnabled ? $this->resolveMailTemplateManagePath($userId) : '',
			'subjectGenerationAvailable' => $this->capabilities->isSubjectGenerationAvailable(),
			'recipientLimits' => $this->getRecipientLimits(),
			'deviceContactsAvailable' => $this->isDeviceContactsAvailable(),
			'signaturesAvailable' => $this->isSignaturesAvailable(),
			'composeBootstrapVersion' => 1,
		] + $this->getLargeAttachmentInfo();
	}

	public function getRecipientLimits(): array
	{
		return $this->capabilities->getRecipientLimits();
	}

	public function isSignaturesAvailable(): bool
	{
		return $this->capabilities->isSignaturesAvailable();
	}

	public function isMailTemplatesEnabled(): bool
	{
		return $this->capabilities->isMailTemplatesEnabled();
	}

	public function isLargeAttachmentEnabled(): bool
	{
		return $this->capabilities->isLargeAttachmentEnabled();
	}

	protected function isDeviceContactsAvailable(): bool
	{
		return $this->capabilities->isDeviceContactsAvailable();
	}

	protected function getLargeAttachmentInfo(): array
	{
		return $this->capabilities->getLargeAttachmentInfo();
	}

	public function isLargeAttachmentAvailable(): bool
	{
		return $this->capabilities->isLargeAttachmentAvailable();
	}

	private function isMailTemplateSaveAvailable(int $userId): bool
	{
		return $this->capabilities->isMailTemplateSaveAvailable($userId);
	}

	private function resolveMailTemplateManagePath(int $userId): string
	{
		return $this->capabilities->resolveMailTemplateManagePath($userId);
	}
}

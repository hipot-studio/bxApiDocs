<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Internal\Integration\Mail;

use Bitrix\Mail\Public\Exception\SignaturePreparationException;
use Bitrix\Mail\Public\Service\ComposeReadContext;
use Bitrix\Mail\Public\Service\ComposeReadService;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

class ComposeRead
{
	public function __construct(private ?ComposeReadService $service = null)
	{
	}

	public function isAvailable(): bool
	{
		if (
			!Loader::includeModule('mail')
			|| !class_exists(ComposeReadService::class)
			|| !class_exists(ComposeReadContext::class)
		)
		{
			return false;
		}
		foreach (['prepare', 'getConfig', 'getSenderContext', 'getDraft'] as $method)
		{
			if (!method_exists(ComposeReadService::class, $method))
			{
				return false;
			}
		}

		return true;
	}

	public function getConfig(): array
	{
		return $this->getComposeReader()->getConfig();
	}

	public function isSnapshotAvailable(): bool
	{
		return static::class === self::class
			&& $this->isAvailable()
			&& ($this->service === null || get_class($this->service) === ComposeReadService::class)
			&& method_exists(ComposeReadService::class, 'prepareSnapshot')
			&& method_exists(ComposeReadService::class, 'materializeSnapshot');
	}

	/** Keeps foreign opaque contexts inside the adapter, including the eager compatibility path. */
	public function prepareSnapshot(int $userId): ?array
	{
		if (!$this->isSnapshotAvailable())
		{
			$result = $this->getPreparedSenderContext($userId);

			return $result === null ? null : ['mode' => 'ready', 'ready' => $result];
		}
		$mail = $this->getComposeReader();
		try
		{
			$prepared = $mail->prepareSnapshot($userId);
		}
		catch (SignaturePreparationException)
		{
			return null;
		}
		if (($prepared['mode'] ?? null) === 'snapshot')
		{
			return $prepared;
		}

		return ['mode' => 'ready', 'ready' => $mail->getSenderContext($userId, $prepared['ready'])];
	}

	public static function materializeSnapshot(int $userId, array $snapshot): Result
	{
		return ComposeReadService::materializeSnapshot($userId, $snapshot);
	}

	public function getPreparedSenderContext(int $userId): ?Result
	{
		$mail = $this->getComposeReader();
		try
		{
			$context = $mail->prepare($userId);
		}
		catch (SignaturePreparationException)
		{
			// A failed signature preparation leaves the legacy core sender cache usable.
			return null;
		}

		return $mail->getSenderContext($userId, $context);
	}

	public function getDraft(int $userId, int $draftId): Result
	{
		return $this->getComposeReader()->getDraft($userId, $draftId);
	}

	private function getComposeReader(): ComposeReadService
	{
		return $this->service ??= new ComposeReadService();
	}
}

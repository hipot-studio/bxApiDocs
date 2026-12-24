<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Public\Service;

use Bitrix\MailMobile\Internal\Integration\Mail\ComposeRead;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class ComposeBootstrapService
{
	public function __construct(
		private readonly ?ComposeRead $composeReadService = null,
		private readonly ?ComposeContactsService $contactsService = null,
	)
	{
	}

	/**
	 * Prepares the ordinary mail form completely before releasing the caller's session.
	 *
	 * @param int $userId
	 * @param int $version
	 * @param int|null $draftId
	 * @param callable $releaseSession
	 * @return Result
	 */
	public function load(int $userId, int $version, ?int $draftId, callable $releaseSession): Result
	{
		if ($userId <= 0)
		{
			return $this->fail('Invalid compose owner.', 'COMPOSE_INVALID_USER_ID');
		}
		if ($version !== 1)
		{
			return $this->fail('Unsupported compose version.', 'COMPOSE_VERSION_UNSUPPORTED');
		}
		if ($draftId !== null && $draftId <= 0)
		{
			return $this->fail('Invalid draft identifier.', 'COMPOSE_INVALID_DRAFT_ID', 'draft');
		}

		$part = 'config';
		try
		{
			if (!$this->isPublicReadAvailable())
			{
				return $this->fail('Compose bootstrap is unavailable.', 'COMPOSE_BOOTSTRAP_UNSUPPORTED');
			}
			$mail = $this->composeReadService ?? new ComposeRead();
			$config = $mail->getConfig();
			if (!is_bool($config['available'] ?? null) || !is_int($config['retentionDays'] ?? null))
			{
				return $this->preparationFailure($part);
			}

			$part = 'contacts';
			$senderResult = $mail->getPreparedSenderContext($userId);
			$senderData = null;
			if ($senderResult !== null)
			{
				if (!$senderResult->isSuccess())
				{
					return $this->withPart($senderResult, $part);
				}
				$senderData = $senderResult->getData();
				if (
					!is_array($senderData['senders'] ?? null)
					|| !array_key_exists('signatureContext', $senderData)
					|| ($senderData['signatureContext'] !== null && !is_array($senderData['signatureContext']))
				)
				{
					return $this->preparationFailure($part);
				}
			}
			$contacts = ($this->contactsService ?? new ComposeContactsService())->get($userId, $senderData);
			if (!is_array($contacts['senders'] ?? null) || !is_bool($contacts['signaturesAvailable'] ?? null))
			{
				return $this->preparationFailure($part);
			}

			$draft = null;
			if ($draftId !== null && $config['available'])
			{
				$part = 'draft';
				$draftResult = $mail->getDraft($userId, $draftId);
				if (!$draftResult->isSuccess())
				{
					return $this->withPart($draftResult, $part);
				}
				$draft = $draftResult->getData()['draft'] ?? null;
				if (!is_array($draft))
				{
					return $this->preparationFailure($part);
				}
			}
			$result = (new Result())->setData([
				'version' => 1,
				'config' => $config,
				'contacts' => $contacts,
				'signatureContext' => $contacts['signaturesAvailable'] ? ($senderData['signatureContext'] ?? null) : null,
				'draft' => $draft,
			]);
		}
		catch (\Bitrix\Main\AccessDeniedException)
		{
			return $this->fail('Access denied.', 403, $part);
		}
		catch (\Throwable)
		{
			return $this->preparationFailure($part);
		}

		$releaseSession();

		return $result;
	}

	/** Prepares all providers and draft hydration before returning a scalar-only read snapshot. */
	public function prepareSnapshot(int $userId, int $version, ?int $draftId): Result
	{
		if ($userId <= 0)
		{
			return $this->fail('Invalid compose owner.', 'COMPOSE_INVALID_USER_ID');
		}
		if ($version !== 1)
		{
			return $this->fail('Unsupported compose version.', 'COMPOSE_VERSION_UNSUPPORTED');
		}
		if ($draftId !== null && $draftId <= 0)
		{
			return $this->fail('Invalid draft identifier.', 'COMPOSE_INVALID_DRAFT_ID', 'draft');
		}
		$part = 'config';
		try
		{
			$mail = $this->composeReadService ?? new ComposeRead();
			$contacts = $this->contactsService ?? new ComposeContactsService();
			if (static::class !== self::class || get_class($contacts) !== ComposeContactsService::class
				|| !$mail->isSnapshotAvailable())
			{
				$result = $this->load($userId, $version, $draftId, static function (): void {});

				return $result->isSuccess()
					? (new Result())->setData(['mode' => 'ready', 'ready' => $result->getData()])
					: $result;
			}
			$config = $mail->getConfig();
			if (!is_bool($config['available'] ?? null) || !is_int($config['retentionDays'] ?? null))
			{
				return $this->preparationFailure($part);
			}
			$part = 'contacts';
			$mailPrepared = $mail->prepareSnapshot($userId);
			$mailSnapshot = null;
			$senderData = null;
			if (($mailPrepared['mode'] ?? null) === 'snapshot')
			{
				$mailSnapshot = $mailPrepared['snapshot'];
				$contactsPrepared = $contacts->prepareSnapshot($userId, $mailSnapshot);
				if ($contactsPrepared['mode'] === 'ready')
				{
					$senderData = $contactsPrepared['senderContext'];
				}
			}
			else
			{
				if ($mailPrepared !== null)
				{
					$senderResult = $mailPrepared['ready'];
					if (!$senderResult->isSuccess())
					{
						return $this->withPart($senderResult, $part);
					}
					$senderData = $senderResult->getData();
					if (!is_array($senderData['senders'] ?? null)
						|| !array_key_exists('signatureContext', $senderData)
						|| ($senderData['signatureContext'] !== null && !is_array($senderData['signatureContext'])))
					{
						return $this->preparationFailure($part);
					}
				}
				$contactsPrepared = ['mode' => 'ready', 'ready' => $contacts->get($userId, $senderData)];
			}
			if ($contactsPrepared['mode'] === 'ready' && (!is_array($contactsPrepared['ready']['senders'] ?? null)
				|| !is_bool($contactsPrepared['ready']['signaturesAvailable'] ?? null)))
			{
				return $this->preparationFailure($part);
			}
			$draft = null;
			if ($draftId !== null && $config['available'])
			{
				$part = 'draft';
				$draftResult = $mail->getDraft($userId, $draftId);
				if (!$draftResult->isSuccess())
				{
					return $this->withPart($draftResult, $part);
				}
				$draft = $draftResult->getData()['draft'] ?? null;
				if (!is_array($draft))
				{
					return $this->preparationFailure($part);
				}
			}
			if ($contactsPrepared['mode'] === 'snapshot')
			{
				$snapshot = [
					'version' => 1,
					'ownerId' => $userId,
					'config' => $config,
					'contactsSnapshot' => $contactsPrepared['snapshot'],
					'mailSnapshot' => $mailSnapshot,
					'draft' => $draft,
				];
				try
				{
					$snapshot = self::copySnapshot($snapshot);
					self::assertSnapshot($userId, $snapshot);

					return (new Result())->setData(['mode' => 'snapshot', 'snapshot' => $snapshot]);
				}
				catch (\InvalidArgumentException)
				{
				}
				$senderData = ComposeRead::materializeSnapshot($userId, $mailSnapshot)->getData();
				$readyContacts = ComposeContactsService::materializeSnapshot(
					$userId, $contactsPrepared['snapshot'], $senderData,
				);
			}
			else
			{
				$readyContacts = $contactsPrepared['ready'];
			}

			return (new Result())->setData(['mode' => 'ready', 'ready' => self::assemble(
				$config, $readyContacts, $senderData, $draft,
			)]);
		}
		catch (\Bitrix\Main\AccessDeniedException)
		{
			return $this->fail('Access denied.', 403, $part);
		}
		catch (\Throwable)
		{
			return $this->preparationFailure($part);
		}
	}

	public static function materializeSnapshot(int $userId, array $snapshot): Result
	{
		self::assertSnapshot($userId, $snapshot);
		$senders = $snapshot['mailSnapshot'] === null
			? null
			: ComposeRead::materializeSnapshot($userId, $snapshot['mailSnapshot'])->getData();
		$contacts = ComposeContactsService::materializeSnapshot($userId, $snapshot['contactsSnapshot'], $senders);

		return (new Result())->setData(self::assemble($snapshot['config'], $contacts, $senders, $snapshot['draft']));
	}

	private static function assemble(array $config, array $contacts, ?array $senders, ?array $draft): array
	{
		return [
			'version' => 1,
			'config' => $config,
			'contacts' => $contacts,
			'signatureContext' => $contacts['signaturesAvailable'] ? ($senders['signatureContext'] ?? null) : null,
			'draft' => $draft,
		];
	}

	private static function assertSnapshot(int $userId, array $snapshot): void
	{
		if ($userId <= 0 || ($snapshot['version'] ?? null) !== 1 || ($snapshot['ownerId'] ?? null) !== $userId
			|| !is_array($snapshot['config'] ?? null) || !is_bool($snapshot['config']['available'] ?? null)
			|| !is_int($snapshot['config']['retentionDays'] ?? null)
			|| !is_array($snapshot['contactsSnapshot'] ?? null)
			|| ($snapshot['contactsSnapshot']['version'] ?? null) !== 1
			|| ($snapshot['contactsSnapshot']['ownerId'] ?? null) !== $userId
			|| !is_bool($snapshot['contactsSnapshot']['capabilities']['signaturesAvailable'] ?? null)
			|| !array_key_exists('mailSnapshot', $snapshot)
			|| ($snapshot['mailSnapshot'] !== null && (!is_array($snapshot['mailSnapshot'])
				|| ($snapshot['mailSnapshot']['version'] ?? null) !== 1
				|| ($snapshot['mailSnapshot']['ownerId'] ?? null) !== $userId))
			|| !array_key_exists('draft', $snapshot) || ($snapshot['draft'] !== null && !is_array($snapshot['draft'])))
		{
			throw new \InvalidArgumentException('Invalid bootstrap snapshot owner, version or shape.');
		}
		self::copySnapshot($snapshot);
	}

	private static function copySnapshot(array $source, int $depth = 0): array
	{
		if ($depth > 64)
		{
			throw new \InvalidArgumentException('Invalid bootstrap snapshot depth.');
		}
		$copy = [];
		foreach ($source as $key => $value)
		{
			if (\ReflectionReference::fromArrayElement($source, $key) !== null
				|| (!is_scalar($value) && $value !== null && !is_array($value)))
			{
				throw new \InvalidArgumentException('Invalid bootstrap snapshot value.');
			}
			$copy[$key] = is_array($value) ? self::copySnapshot($value, $depth + 1) : $value;
		}

		return $copy;
	}

	protected function isPublicReadAvailable(): bool
	{
		return ($this->composeReadService ?? new ComposeRead())->isAvailable();
	}

	private function withPart(Result $source, string $part): Result
	{
		$result = new Result();
		foreach ($source->getErrors() as $error)
		{
			$result->addError(new Error(
				$error->getMessage(),
				$error->getCode(),
				array_replace((array)$error->getCustomData(), ['composePart' => $part]),
			));
		}

		return $result;
	}

	private function preparationFailure(string $part): Result
	{
		return $this->fail('Compose preparation failed.', 'COMPOSE_BOOTSTRAP_FAILED', $part);
	}

	private function fail(string $message, string|int $code, ?string $part = null): Result
	{
		return (new Result())->addError(new Error($message, $code, $part === null ? null : ['composePart' => $part]));
	}
}

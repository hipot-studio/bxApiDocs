<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClient;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignaturePolicyRepository;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class OpenRecoveryBinding
{
	private const UNAVAILABLE_STATUS_TTL = 30;

	public function __construct(
		private readonly Configuration $configuration = new Configuration(),
		private readonly ?Cache $capabilityCache = null,
	)
	{
	}

	public function load(
		ProtocolClientInterface $client, bool $hasUnresolvedAttempt = false, ?float $deadline = null,
	): Result
	{
		try
		{
			$repository = new SignaturePolicyRepository();
			$row = $repository->getCurrent();
			$identity = $this->connectionIdentity();
			if (!$this->matchesConnection($row, $identity))
			{
				return $this->failure('open_authority_mismatch');
			}
			$binding = $row['OPEN_RECOVERY_BINDING'] ?? null;
			$enabled = $binding !== null && $this->isAvailable($row);
			if (!$enabled)
			{
				if ($row === null && $hasUnresolvedAttempt)
				{
					// An unchanged legacy request may replay its existing token. Never
					// establish recovery authority from that request's unresolved debt.
					return (new Result())->setData(['available' => false]);
				}
				if (!$client instanceof ProtocolClient || !$client->isTrustedTransport())
				{
					return (new Result())->setData(['available' => false]);
				}
				$cache = $hasUnresolvedAttempt ? null : $this->optionalStatusCache($identity);
				if ($cache !== null && $cache->getVars() === ['available' => false])
				{
					return (new Result())->setData(['available' => false]);
				}
				try
				{
					$response = $client->getWebhookSignatureStatus($deadline);
					$status = $response->isSuccess() ? SignatureStatus::validate($response->getData()) : null;
				}
				catch (\Throwable)
				{
					$status = null;
				}
				if ($status !== null && $row !== null
					&& ($row['PLATFORM_ID'] !== $status['platform_instance_id'] || $row['HOST_ID'] !== $status['host_id']))
				{
					return $this->failure('open_authority_mismatch');
				}
				if ($status === null || !isset($status['openRecovery']))
				{
					$this->cacheUnavailableStatus($this->optionalStatusCache($identity));
					return (new Result())->setData(['available' => false]);
				}
				$row ??= $repository->bind($status);
				if ($row['PLATFORM_ID'] !== $status['platform_instance_id'] || $row['HOST_ID'] !== $status['host_id'])
				{
					return $this->failure('open_authority_mismatch');
				}
				$row = $repository->recordOpenRecoveryStatus($status, $identity, configuration: $this->configuration);
				$binding = $row['OPEN_RECOVERY_BINDING'];
				if (!in_array($row['OPEN_RECOVERY_ENABLED'], [true, 'Y', 1, '1'], true))
				{
					$this->cacheUnavailableStatus($this->optionalStatusCache($identity));
				}
			}

			return $this->bindingResult($row, $binding);
		}
		catch (\Throwable)
		{
			return $this->failure('open_authority_mismatch');
		}
	}

	/** Reads the saved authority without probing or updating the signature policy. */
	public function loadStored(): Result
	{
		try
		{
			$row = (new SignaturePolicyRepository())->getCurrent();
			$binding = $row['OPEN_RECOVERY_BINDING'] ?? null;
			if ($binding === null || !$this->matchesConnection($row, $this->connectionIdentity()))
			{
				return $this->failure('open_authority_mismatch');
			}

			return $this->bindingResult($row, $binding);
		}
		catch (\Throwable)
		{
			return $this->failure('open_authority_mismatch');
		}
	}

	public function refreshStatus(array $status): Result
	{
		try
		{
			$identity = $this->connectionIdentity();
			(new SignaturePolicyRepository())->recordOpenRecoveryStatus(
				$status, $identity, configuration: $this->configuration,
			);
			if (isset($status['openRecovery']) && !$status['openRecovery']['enabled'])
			{
				$this->cacheUnavailableStatus($this->optionalStatusCache($identity));
			}
			return new Result();
		}
		catch (\Throwable)
		{
			return $this->failure('open_authority_mismatch');
		}
	}

	public function markUnavailable(): void
	{
		$identity = $this->connectionIdentity();
		if ((new SignaturePolicyRepository())->markOpenRecoveryUnavailable($identity, $this->configuration))
		{
			$this->cacheUnavailableStatus($this->optionalStatusCache($identity));
		}
	}

	public function confirmLegacyBinding(
		ProtocolClientInterface $client,
		string $expectedPlatformId,
		string $expectedHostId,
	): Result
	{
		if (!$client instanceof ProtocolClient || !$client->isTrustedTransport())
		{
			return $this->failure('open_recovery_untrusted_transport');
		}
		$identity = $this->connectionIdentity();
		$response = $client->getWebhookSignatureStatus();
		$status = $response->isSuccess() ? SignatureStatus::validate($response->getData()) : null;
		if ($status === null || $status['platform_instance_id'] !== $expectedPlatformId
			|| $status['host_id'] !== $expectedHostId || !($status['openRecovery']['enabled'] ?? false))
		{
			return $this->failure('open_authority_mismatch');
		}
		try
		{
			$repository = new SignaturePolicyRepository();
			$repository->getCurrent() ?? $repository->bind($status);
			$repository->recordOpenRecoveryStatus($status, $identity, true, $this->configuration);
			\CEventLog::Add(['SEVERITY' => 'INFO', 'AUDIT_TYPE_ID' => 'DISK_VO_OPEN_LEGACY_BINDING',
				'MODULE_ID' => 'disk', 'ITEM_ID' => $expectedHostId, 'DESCRIPTION' => 'Legacy open binding confirmed.']);

			return (new Result())->setData(['confirmed' => true]);
		}
		catch (\Throwable)
		{
			return $this->failure('open_authority_mismatch');
		}
	}

	public static function calculateConnectionIdentity(string $server, string $keyId): string
	{
		return hash('sha256', rtrim($server, '/') . "\0" . $keyId);
	}

	private function connectionIdentity(): string
	{
		return self::calculateConnectionIdentity(
			(string)$this->configuration->getServer(), $this->configuration->getKeyId(),
		);
	}

	private function matchesConnection(?array $row, string $identity): bool
	{
		$fence = $row['KEY_FENCE'] ?? null;
		if ($fence !== null && !hash_equals($fence['current'],
			hash('sha256', $row['BINDING_ID'] . "\0" . $this->configuration->getWebhookSecret())))
		{
			return false;
		}
		$binding = $row['OPEN_RECOVERY_BINDING'] ?? null;

		return $binding === null || ($binding['connectionIdentity'] ?? null) === $identity;
	}

	private function isAvailable(array $row): bool
	{
		return (int)$row['OPEN_RECOVERY_PROTOCOL'] === 1
			&& in_array($row['OPEN_RECOVERY_ENABLED'], [true, 'Y', 1, '1'], true);
	}

	private function bindingResult(array $row, array $binding): Result
	{
		return (new Result())->setData([
			'available' => $this->isAvailable($row),
			'platformId' => $row['PLATFORM_ID'], 'hostId' => $row['HOST_ID'],
			'connectionRevision' => (int)$binding['connectionRevision'],
			'legacyConfirmedRevision' => (int)$binding['legacyConfirmedRevision'],
		]);
	}

	private function optionalStatusCache(string $identity): ?Cache
	{
		try
		{
			$key = hash('sha256', $identity . "\0" . hash('sha256', (string)$this->configuration->getApiSecret())
				. "\0" . hash('sha256', (string)$this->configuration->getWebhookSecret()));
			$cache = $this->capabilityCache ?? Cache::createInstance();
			$cache->noOutput();
			$cache->initCache(self::UNAVAILABLE_STATUS_TTL, $key,
				'/disk/vibeoffice/open_recovery_status/' . substr($key, 0, 2) . '/' . $key . '/');

			return $cache;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function cacheUnavailableStatus(?Cache $cache): void
	{
		try
		{
			if ($cache?->startDataCache())
			{
				$cache->endDataCache(['available' => false]);
			}
		}
		catch (\Throwable)
		{
			// An optional probe must not require the cache backend to be available.
		}
	}

	private function failure(string $code): Result
	{
		return (new Result())->addError(new Error('Open recovery connection is not confirmed.', $code));
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service;

use Bitrix\AiAssistant\Model\JwtRevocationTable;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Repository\McpIssuedTokenRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Throwable;

class RevocationService
{
	private JwtRevocationTable $dataSource;
	private readonly \Closure $registryCleanup;
	private readonly ?TracedLogger $logger;
	private const HASH_ALGO = 'sha256';

	public function __construct(?callable $registryCleanup = null, ?TracedLogger $logger = null)
	{
		$this->dataSource = ServiceLocator::getInstance()->get(JwtRevocationTable::class);
		$this->registryCleanup = $registryCleanup !== null
			? \Closure::fromCallable($registryCleanup)
			: static function(int $puid, int $iat, int $exp): void {
				(new McpIssuedTokenRepository())->deleteByRevocationKey($puid, $iat, $exp);
			};
		$this->logger = $logger ?? $this->getLogger();
	}

	/**
	 * @return bool True when the revocation record exists: stored by this call, stored earlier or not
	 * needed because the token has already expired. False when the record could not be confirmed.
	 */
	public function revoke(string $aud, int $puid, int $iat, int $exp): bool
	{
		// Revocation goes first: interrupted in the middle, a leftover registry row is a dead
		// connection in the UI, while a lost one would hide a token that still works.
		$revoked = $this->storeRevocation($aud, $puid, $iat, $exp);

		// Registry cleanup is best-effort and never affects the result: the caller revokes tokens
		// in a batch, and an exception here would break the revocation of the remaining ones.
		// It runs only on a confirmed revocation: dropping the row on an unconfirmed one would
		// show "no connection" in the UI while the token still works.
		if ($revoked)
		{
			try
			{
				($this->registryCleanup)($puid, $iat, $exp);
			}
			catch (Throwable $exception)
			{
				try
				{
					$this->logger?->warning('Cannot clean MCP issued token registry', [
						'puid' => $puid,
						'iat' => $iat,
						'exceptionClass' => $exception::class,
					]);
				}
				catch (Throwable)
				{
				}
			}
		}

		return $revoked;
	}

	private function storeRevocation(string $aud, int $puid, int $iat, int $exp): bool
	{
		if ($exp - time() <= 0)
		{
			return true; // expired; normal validators reject it without a revocation record
		}

		try
		{
			$added = $this->dataSource->add([
				'HASH' => $this->makeRevocationId($aud, $puid, $iat, $exp),
				'AUD' => $this->normalizeAud($aud),
				'PUID' => $puid,
				'IAT' => $iat,
				'EXP' => $exp,
				'DATE_CREATE' => new DateTime(),
				'EXPIRES_AT' => DateTime::createFromTimestamp($exp),
			]);

			if ($added->isSuccess())
			{
				return true;
			}
		}
		catch (Throwable)
		{
			// A duplicate is the expected failure here, so the record is confirmed by a read below.
		}

		try
		{
			return $this->isRevoked($aud, $puid, $iat, $exp);
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private function getLogger(): ?TracedLogger
	{
		try
		{
			return ServiceLocator::getInstance()->get(TracedLogger::class);
		}
		catch (Throwable)
		{
			return null;
		}
	}

	/**
	 * Build revocation id based on canonicalized values.
	 */
	private function makeRevocationId(string|array $aud, int $puid, int $iat, int $exp): string
	{
		$canonAud = $this->normalizeAud($aud);
		$payload = $canonAud . '|' . $puid . '|' . $iat . '|' . $exp;

		return hash(self::HASH_ALGO, $payload);
	}

	private function normalizeAud(string|array $aud): string
	{
		if (is_array($aud))
		{
			$lower = array_map(static fn($v) => mb_strtolower((string)$v), $aud);
			sort($lower, SORT_STRING);

			return implode(',', $lower);
		}

		return mb_strtolower($aud);
	}

	/**
	 * Any revocation record of the same token identity, EXP aside. The MCP server keys revocation
	 * by (AUD, PUID, IAT) only, so a token repeating the identity of an already closed one is dead
	 * there whatever its own expiration is. Unlike isRevoked(), no TTL shortcut: the caller asks
	 * about a token it has just received, and the record to find belongs to another token.
	 */
	public function isIdentityRevoked(string|array $aud, int $puid, int $iat): bool
	{
		$row = $this->dataSource->getList([
			'filter' => [
				'=AUD' => $this->normalizeAud($aud),
				'=PUID' => $puid,
				'=IAT' => $iat,
			],
			'select' => ['HASH'],
			'limit' => 1,
		])->fetch();

		return (bool)$row;
	}

	public function isRevoked(string|array $aud, int $puid, int $iat, int $exp): bool
	{
		$ttl = $exp - time();
		if ($ttl <= 0)
		{
			return false; // expired; normal validators will reject it anyway
		}

		$hash = $this->makeRevocationId($aud, $puid, $iat, $exp);

		$row = $this->dataSource->getList([
			'filter' => ['=HASH' => $hash],
			'select' => ['HASH'],
			'limit' => 1,
		])->fetch();

		return (bool)$row;
	}
}

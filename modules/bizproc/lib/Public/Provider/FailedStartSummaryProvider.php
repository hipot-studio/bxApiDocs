<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugSessionRepository;
use Bitrix\Bizproc\Internal\Service\Debugger\TraceMessageCatalog;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Security\Cipher;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Security\SecurityException;
use Bitrix\Main\Web\Json;

final class FailedStartSummaryProvider
{
	private const CURSOR_VERSION = 1;
	private const CURSOR_SALT = 'bizproc.failed-start-summary.v1';
	private readonly DebugSessionRepository $repository;

	public function __construct()
	{
		$this->repository = new DebugSessionRepository();
	}

	/**
	 * Returns failed-start summaries for the current user and template.
	 *
	 * @param int $templateId
	 * @param string|null $cursor Opaque continuation cursor returned by this provider.
	 * @param int $limit
	 * @return array{items: array, nextCursor: ?string}
	 */
	public function listByTemplate(int $templateId, ?string $cursor = null, int $limit = 20): array
	{
		$userId = $this->getOwner();
		if ($templateId <= 0 || $limit < 1 || $limit > 100)
		{
			throw new ArgumentException('Invalid summary arguments.');
		}
		$state = $cursor === null ? null : $this->decodeCursor($cursor, $userId, $templateId);
		$page = $this->repository->getFailedStartSummaryPage($userId, $templateId, $state, $limit);

		return [
			'items' => array_map($this->project(...), $page['items']),
			'nextCursor' => $page['state'] === null ? null : $this->encodeCursor($page['state'], $userId, $templateId),
		];
	}

	/**
	 * Returns the current user's failed-start summary, or null when no eligible session exists.
	 *
	 * @param int $sessionId
	 * @param int $templateId
	 * @return array{id: int, startedAt: float, message: string, code: string}|null
	 */
	public function getById(int $sessionId, int $templateId): ?array
	{
		$userId = $this->getOwner();
		if ($sessionId <= 0 || $templateId <= 0)
		{
			throw new ArgumentException('Invalid summary arguments.');
		}
		$row = $this->repository->findFailedStartSummary($sessionId, $userId, $templateId);

		return $row === null ? null : $this->project($row);
	}

	private function getOwner(): int
	{
		$id = (int)CurrentUser::get()->getId();
		if ($id <= 0)
		{
			throw new AccessDeniedException();
		}

		return $id;
	}

	private function project(array $row): array
	{
		return [
			'id' => (int)$row['ID'],
			'startedAt' => (float)$row['START_TIME'],
			'message' => TraceMessageCatalog::forTrace(TraceType::Error, '', ['error_code' => 'start_failed']),
			'code' => 'start_failed',
		];
	}

	private function encodeCursor(array $state, int $userId, int $templateId): string
	{
		$payload = Json::encode([
			'version' => self::CURSOR_VERSION,
			'owner' => $userId,
			'template' => $templateId,
			'state' => $state,
		]);
		$signer = new Signer();
		$encrypted = (new Cipher())->encrypt($payload, $this->getEncryptionKey($signer));

		return $signer->sign(base64_encode($encrypted), self::CURSOR_SALT);
	}

	private function decodeCursor(string $cursor, int $userId, int $templateId): array
	{
		try
		{
			if ($cursor === '' || strlen($cursor) > 4096)
			{
				throw new ArgumentException('Invalid summary cursor.', 'cursor');
			}
			$signer = new Signer();
			$encrypted = base64_decode($signer->unsign($cursor, self::CURSOR_SALT), true);
			if ($encrypted === false || strlen($encrypted) < 48)
			{
				throw new ArgumentException('Invalid summary cursor.', 'cursor');
			}
			$payload = Json::decode((new Cipher())->decrypt($encrypted, $this->getEncryptionKey($signer)));
			if (!is_array($payload)
				|| ($payload['version'] ?? null) !== self::CURSOR_VERSION
				|| ($payload['owner'] ?? null) !== $userId
				|| ($payload['template'] ?? null) !== $templateId
				|| !is_array($payload['state'] ?? null))
			{
				throw new ArgumentException('Invalid summary cursor.', 'cursor');
			}

			return $payload['state'];
		}
		catch (ArgumentException | SecurityException | BadSignatureException)
		{
			throw new ArgumentException('Invalid summary cursor.', 'cursor');
		}
	}

	private function getEncryptionKey(Signer $signer): string
	{
		return $signer->getSignature('encryption-key', self::CURSOR_SALT . '.key');
	}
}

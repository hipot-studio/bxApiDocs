<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\UI\RichText\Disk\Proof;
use Bitrix\UI\RichText\Disk\SignedScope;

final class UploadScope
{
	public function sign(
		int $userId,
		int $entityTypeId,
		int $ufId,
		?int $itemId,
		string $formNonce,
		int $expiresAt,
		?int $categoryId = null,
	): string
	{
		if (!class_exists(SignedScope::class) || !interface_exists(\Bitrix\UI\RichText\Disk\ContextProvider::class))
		{
			throw new \InvalidArgumentException('UI rich text Disk API is unavailable.');
		}

		if (!$this->isValidIdentity($userId, $entityTypeId, $ufId, $itemId, $formNonce)
			|| ($categoryId !== null && ($itemId !== null || $categoryId < 0)) || $expiresAt < 1)
		{
			throw new \InvalidArgumentException('A complete CRM rich text upload scope is required.');
		}

		return (new SignedScope())->sign(
			$userId,
			'crm',
			ContextProvider::class,
			['entityTypeId' => $entityTypeId, 'ufId' => $ufId, 'itemId' => $itemId, 'categoryId' => $categoryId],
			$formNonce,
			$expiresAt,
		);
	}

	public function verify(
		string $signedScope,
		int $userId,
		int $entityTypeId,
		int $ufId,
		?int $itemId,
		string $formNonce,
		int $now,
		?int $categoryId = null,
	): bool
	{
		$claims = $this->resolveForUser($signedScope, $userId, $now);

		return $claims !== null
			&& $claims['entityTypeId'] === $entityTypeId
			&& $claims['ufId'] === $ufId
			&& $claims['itemId'] === $itemId
			&& $claims['formNonce'] === $formNonce
			&& $claims['categoryId'] === $categoryId;
	}

	/** @return array{entityTypeId: int, ufId: int, itemId: ?int, categoryId: ?int, formNonce: string}|null */
	public function resolveForUser(string $signedScope, int $userId, int $now): ?array
	{
		if (!class_exists(SignedScope::class))
		{
			return null;
		}

		$claims = (new SignedScope())->resolveForUser($signedScope, $userId, $now);
		if ($claims === null || $claims['moduleId'] !== 'crm'
			|| $claims['providerClass'] !== ContextProvider::class)
		{
			return null;
		}

		$identity = $claims['identity'];
		$entityTypeId = $identity['entityTypeId'] ?? null;
		$ufId = $identity['ufId'] ?? null;
		$itemId = $identity['itemId'] ?? null;
		$categoryId = $identity['categoryId'] ?? null;
		$formNonce = $claims['nonce'];
		if (!is_int($entityTypeId) || !is_int($ufId)
			|| ($itemId !== null && !is_int($itemId))
			|| ($categoryId !== null && (!is_int($categoryId) || $categoryId < 0 || $itemId !== null))
			|| !$this->isValidIdentity($userId, $entityTypeId, $ufId, $itemId, $formNonce))
		{
			return null;
		}

		return [
			'entityTypeId' => $entityTypeId,
			'ufId' => $ufId,
			'itemId' => $itemId,
			'categoryId' => $categoryId,
			'formNonce' => $formNonce,
		];
	}

	public function signUploadProof(string $signedScope, int $userId, int $objectId, int $now): ?string
	{
		if ($this->resolveForUser($signedScope, $userId, $now) === null)
		{
			return null;
		}

		return (new Proof())->sign($signedScope, $userId, 'upload', [$objectId], $now);
	}

	public function verifyUploadProof(
		string $proof,
		string $signedScope,
		int $userId,
		int $objectId,
		int $now,
	): bool
	{
		return $this->resolveForUser($signedScope, $userId, $now) !== null
			&& (new Proof())->verify($proof, $signedScope, $userId, 'upload', [$objectId], $now);
	}

	private function isValidIdentity(
		int $userId,
		int $entityTypeId,
		int $ufId,
		?int $itemId,
		string $formNonce,
	): bool
	{
		return $userId > 0
			&& $entityTypeId > 0
			&& $ufId > 0
			&& ($itemId === null || $itemId > 0)
			&& preg_match('/^[a-zA-Z0-9_-]{16,128}$/D', $formNonce) === 1;
	}
}

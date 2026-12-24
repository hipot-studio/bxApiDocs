<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service;

/** Ready data for one trusted, owner-scoped compose read in the current PHP request. */
final class ComposeReadContext
{
	/**
	 * Stores ready data for one owner without retaining services or callbacks.
	 *
	 * @param int $userId
	 * @param array{senders: array, signatureContext: array|null} $data
	 */
	public function __construct(private readonly int $userId, private readonly array $data)
	{
	}

	/**
	 * Returns prepared data only to its owner, without invoking any providers.
	 *
	 * @param int $userId
	 * @return array{senders: array, signatureContext: array|null}|null
	 */
	public function getForUser(int $userId): ?array
	{
		return $userId === $this->userId ? $this->data : null;
	}
}

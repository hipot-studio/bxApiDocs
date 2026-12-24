<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Main\Application;
use Bitrix\Main\Session\SessionInterface;

final class ExternalImportSessionStore
{
	private const KEY = 'disk.externalPicker.imports';
	private const TTL = 1800;
	private const PREPARATIONS_KEY = 'disk.externalPicker.preparations';
	private const PREPARATION_TTL = 60;
	private const MAX_PREPARATIONS = 32;

	private readonly SessionInterface $session;

	public function __construct(private readonly int $userId)
	{
		$this->session = Application::getInstance()->getSession();
	}

	public function open(): void
	{
		if (!$this->session->isStarted() && !$this->session->start())
		{
			throw new \RuntimeException('Unable to start the import session.');
		}
	}

	public function release(): void
	{
		if ($this->session->isStarted())
		{
			$this->session->save();
		}
	}

	public function has(int $importId, string $provider, string $connectionId): bool
	{
		$entry = $this->getActiveEntries()[$importId] ?? null;

		return $entry !== null
			&& $entry['userId'] === $this->userId
			&& $entry['provider'] === $provider
			&& $entry['connectionId'] === $connectionId
		;
	}

	public function save(
		int $importId,
		string $provider,
		string $connectionId,
		?int $fileId = null,
		?string $externalId = null,
		?string $etag = null,
	): void
	{
		$entries = $this->getActiveEntries();
		$entries[$importId] = [
			'userId' => $this->userId,
			'provider' => $provider,
			'connectionId' => $connectionId,
			'expiresAt' => time() + self::TTL,
			'fileId' => $entries[$importId]['fileId'] ?? $fileId,
			'externalId' => $entries[$importId]['externalId'] ?? $externalId,
			'etag' => $entries[$importId]['etag'] ?? $etag,
		];
		$this->session->set(self::KEY, $entries);
	}

	/** @return array<int, int> Completed import ids bound to the unchanged local content. */
	public function getCompletedImports(
		string $provider,
		string $connectionId,
		?string $externalId = null,
		?string $etag = null,
	): array
	{
		$imports = [];
		foreach ($this->getActiveEntries() as $importId => $entry)
		{
			if ($entry['userId'] === $this->userId
				&& $entry['provider'] === $provider
				&& $entry['connectionId'] === $connectionId
				&& !empty($entry['fileId'])
				&& ($externalId === null || ($entry['externalId'] ?? null) === $externalId)
				&& ($etag === null || ($entry['etag'] ?? null) === $etag)
			)
			{
				$imports[(int)$importId] = (int)$entry['fileId'];
			}
		}

		return $imports;
	}

	public function removeConnection(string $provider, string $connectionId): void
	{
		$entries = array_filter(
			$this->getActiveEntries(),
			fn (array $entry): bool =>
				$entry['userId'] !== $this->userId
				|| $entry['provider'] !== $provider
				|| $entry['connectionId'] !== $connectionId,
		);
		$this->session->set(self::KEY, $entries);
		$owner = [$this->userId, $provider, $connectionId];
		$this->session->set(self::PREPARATIONS_KEY, array_filter(
			$this->getActivePreparations(),
			static fn (array $item): bool => $item['owner'] !== $owner,
		));
	}

	public function rememberPreparation(string $provider, string $connectionId, int|string $target, array $data): string
	{
		$this->open();
		try
		{
			$token = bin2hex(random_bytes(16));
			$items = $this->getActivePreparations();
			$items[$token] = [
				'owner' => [$this->userId, $provider, $connectionId],
				'target' => $target,
				'data' => $data,
				'expiresAt' => time() + self::PREPARATION_TTL,
			];
			$this->session->set(self::PREPARATIONS_KEY, array_slice($items, -self::MAX_PREPARATIONS, null, true));

			return $token;
		}
		finally
		{
			$this->release();
		}
	}

	public function takePreparation(string $token, string $provider, string $connectionId, int|string $target): ?array
	{
		if (preg_match('/\A[a-f0-9]{32}\z/', $token) !== 1)
		{
			return null;
		}

		$this->open();
		try
		{
			$items = $this->getActivePreparations();
			$item = $items[$token] ?? null;
			if (
				$item === null
				|| $item['owner'] !== [$this->userId, $provider, $connectionId]
				|| $item['target'] !== $target
			)
			{
				return null;
			}

			unset($items[$token]);
			$this->session->set(self::PREPARATIONS_KEY, $items);

			return $item['data'];
		}
		finally
		{
			$this->release();
		}
	}

	private function getActivePreparations(): array
	{
		$now = time();

		return array_filter(
			$this->session->get(self::PREPARATIONS_KEY) ?? [],
			static fn (array $item): bool => $item['expiresAt'] > $now,
		);
	}

	private function getActiveEntries(): array
	{
		if (!$this->session->has(self::KEY))
		{
			return [];
		}

		$entries = $this->session->get(self::KEY);
		$now = time();
		$active = array_filter($entries, static fn (array $entry): bool => $entry['expiresAt'] > $now);
		if ($active !== $entries)
		{
			$this->session->set(self::KEY, $active);
		}

		return $active;
	}
}

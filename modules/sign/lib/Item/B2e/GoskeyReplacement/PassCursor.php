<?php

namespace Bitrix\Sign\Item\B2e\GoskeyReplacement;

/**
 * Immutable two-level cursor of one replacement pass. Only scalars and scalar arrays.
 */
final readonly class PassCursor
{
	/**
	 * @param array<string, array{uid: string, code: string}> $replacements
	 */
	public function __construct(
		public int $lastCompanyId = 0,
		public int $openCompanyId = 0,
		public int $lastDocumentId = 0,
		public array $replacements = [],
		public int $companies = 0,
		public int $replaced = 0,
		public int $failed = 0,
	)
	{
	}

	public static function fromOption(array $option): self
	{
		return new self(
			lastCompanyId: (int)($option['lastCompanyId'] ?? 0),
			openCompanyId: (int)($option['openCompanyId'] ?? 0),
			lastDocumentId: (int)($option['lastDocumentId'] ?? 0),
			replacements: self::replacementsFromOption($option['replacements'] ?? []),
			companies: (int)($option['companies'] ?? 0),
			replaced: (int)($option['replaced'] ?? 0),
			failed: (int)($option['failed'] ?? 0),
		);
	}

	/**
	 * @return array{
	 *     lastCompanyId: int,
	 *     openCompanyId: int,
	 *     lastDocumentId: int,
	 *     replacements: array<string, array{uid: string, code: string}>,
	 *     companies: int,
	 *     replaced: int,
	 *     failed: int
	 * }
	 */
	public function toOption(): array
	{
		return [
			'lastCompanyId' => $this->lastCompanyId,
			'openCompanyId' => $this->openCompanyId,
			'lastDocumentId' => $this->lastDocumentId,
			'replacements' => $this->replacements,
			'companies' => $this->companies,
			'replaced' => $this->replaced,
			'failed' => $this->failed,
		];
	}

	/**
	 * @param array<string, array{uid: string, code: string}> $map
	 */
	public function openCompany(int $companyId, array $map): self
	{
		return new self(
			lastCompanyId: $this->lastCompanyId,
			openCompanyId: $companyId,
			lastDocumentId: 0,
			replacements: $map,
			companies: $this->companies,
			replaced: $this->replaced,
			failed: $this->failed,
		);
	}

	public function closeCompany(int $id): self
	{
		return new self(
			lastCompanyId: $id,
			openCompanyId: 0,
			lastDocumentId: 0,
			replacements: [],
			companies: $this->companies + 1,
			replaced: $this->replaced,
			failed: $this->failed,
		);
	}

	public function withCounters(int $replaced, int $failed): self
	{
		return new self(
			lastCompanyId: $this->lastCompanyId,
			openCompanyId: $this->openCompanyId,
			lastDocumentId: $this->lastDocumentId,
			replacements: $this->replacements,
			companies: $this->companies,
			replaced: $this->replaced + $replaced,
			failed: $this->failed + $failed,
		);
	}

	public function withDocumentId(int $lastDocumentId): self
	{
		return new self(
			lastCompanyId: $this->lastCompanyId,
			openCompanyId: $this->openCompanyId,
			lastDocumentId: $lastDocumentId,
			replacements: $this->replacements,
			companies: $this->companies,
			replaced: $this->replaced,
			failed: $this->failed,
		);
	}

	/**
	 * @return array<string, array{uid: string, code: string}>
	 */
	private static function replacementsFromOption(mixed $raw): array
	{
		if (!is_array($raw))
		{
			return [];
		}

		$map = [];
		foreach ($raw as $uid => $target)
		{
			if (!is_string($uid) || $uid === '' || !is_array($target))
			{
				continue;
			}

			$targetUid = $target['uid'] ?? null;
			$code = $target['code'] ?? null;
			if (!is_string($targetUid) || $targetUid === '' || !is_string($code) || $code === '')
			{
				continue;
			}

			$map[$uid] = [
				'uid' => $targetUid,
				'code' => $code,
			];
		}

		return $map;
	}
}

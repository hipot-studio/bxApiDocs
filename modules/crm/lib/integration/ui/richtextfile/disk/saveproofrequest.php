<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Main\Web\Json;
use Throwable;

final class SaveProofRequest
{
	private const MAX_ROWS = 1000;
	private const MAX_RECORDS_PER_ROW = DiskValueValidator::MAX_OCCURRENCES;
	private const MAX_JSON_BYTES = 65536;
	private const MAX_PROOF_BYTES = 8192;

	private function __construct(
		public readonly string $signedScope,
		public readonly array $proofs,
	)
	{
	}

	/**
	 * @return self|null Null means that the field supplied no Disk save context.
	 * @throws \InvalidArgumentException If a supplied context is malformed or inconsistent.
	 */
	public static function fromPost(array $post, int $ufId): ?self
	{
		if ($ufId < 1)
		{
			throw new \InvalidArgumentException('Invalid user field ID.');
		}

		$nested = $post['data'] ?? null;
		$rootHasContext = array_key_exists('CRM_RTF_DISK_SCOPE', $post)
			|| array_key_exists('CRM_RTF_DISK_PROOFS', $post);
		$nestedHasContext = is_array($nested) && (
			array_key_exists('CRM_RTF_DISK_SCOPE', $nested)
			|| array_key_exists('CRM_RTF_DISK_PROOFS', $nested)
		);
		if ($rootHasContext && $nestedHasContext)
		{
			throw new \InvalidArgumentException('Ambiguous Disk proof fields.');
		}
		if ($nestedHasContext)
		{
			$post = $nested;
		}

		$allScopes = $post['CRM_RTF_DISK_SCOPE'] ?? null;
		$allProofs = $post['CRM_RTF_DISK_PROOFS'] ?? null;
		if (($allScopes !== null && !is_array($allScopes)) || ($allProofs !== null && !is_array($allProofs)))
		{
			throw new \InvalidArgumentException('Invalid Disk proof fields.');
		}
		$scopeRows = $allScopes[$ufId] ?? null;
		$proofRows = $allProofs[$ufId] ?? null;
		if ($scopeRows === null && $proofRows === null)
		{
			return null;
		}
		if (
			!is_array($scopeRows)
			|| !is_array($proofRows)
			|| $scopeRows === []
			|| count($scopeRows) > self::MAX_ROWS
			|| array_diff_key($scopeRows, $proofRows) !== []
			|| array_diff_key($proofRows, $scopeRows) !== []
		)
		{
			throw new \InvalidArgumentException('Invalid Disk proof rows.');
		}

		$signedScope = null;
		$proofs = [];
		foreach ($scopeRows as $index => $scope)
		{
			if (
				!is_int($index)
				|| $index < 0
				|| !is_string($scope)
				|| $scope === ''
				|| strlen($scope) > self::MAX_PROOF_BYTES
				|| ($signedScope !== null && $scope !== $signedScope)
			)
			{
				throw new \InvalidArgumentException('Inconsistent Disk save scope.');
			}
			$signedScope = $scope;
			$json = $proofRows[$index];
			if (!is_string($json) || strlen($json) > self::MAX_JSON_BYTES)
			{
				throw new \InvalidArgumentException('Invalid Disk proof data.');
			}
			try
			{
				$records = Json::decode($json);
			}
			catch (Throwable)
			{
				throw new \InvalidArgumentException('Invalid Disk proof JSON.');
			}
			if (!is_array($records) || !array_is_list($records) || count($records) > self::MAX_RECORDS_PER_ROW)
			{
				throw new \InvalidArgumentException('Invalid Disk proof list.');
			}
			foreach ($records as $record)
			{
				if (!self::isValidRecord($record))
				{
					throw new \InvalidArgumentException('Invalid Disk proof record.');
				}
				$proofs[$record['proof']] = $record;
			}
		}

		return new self($signedScope, array_values($proofs));
	}

	private static function isValidRecord(mixed $record): bool
	{
		if (
			!is_array($record)
			|| count($record) !== 3
			|| !in_array($record['origin'] ?? null, ['upload', 'selected'], true)
			|| !is_array($record['objectIds'] ?? null)
			|| !array_is_list($record['objectIds'])
			|| $record['objectIds'] === []
			|| count($record['objectIds']) > DiskValueValidator::MAX_OCCURRENCES
			|| !is_string($record['proof'] ?? null)
			|| $record['proof'] === ''
			|| strlen($record['proof']) > self::MAX_PROOF_BYTES
		)
		{
			return false;
		}
		foreach ($record['objectIds'] as $objectId)
		{
			if (!is_int($objectId) || $objectId < 1)
			{
				return false;
			}
		}

		return count(array_unique($record['objectIds'])) === count($record['objectIds'])
			&& ($record['origin'] !== 'upload' || count($record['objectIds']) === 1);
	}
}

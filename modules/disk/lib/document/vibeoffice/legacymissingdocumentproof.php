<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentInfoTable;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Main\Result;

final class LegacyMissingDocumentProof
{
	private const BATCH_SIZE = 50;

	public function __construct(private readonly DocumentStateRepository $repository)
	{
	}

	public static function isCandidate(array $state, string $hostDocKey): bool
	{
		$generation = $state['CONTENT_GENERATION'] ?? null;

		return ($state['KEY_MODE'] ?? null) === HostDocumentKey::MODE_LEGACY
			&& (int)($state['EDIT_SCOPE_VERSION'] ?? 0) === 0
			&& $hostDocKey !== '' && ($state['HOST_DOC_KEY'] ?? null) === $hostDocKey
			&& !HostDocumentKey::isStable($hostDocKey)
			&& (int)($state['OBJECT_ID'] ?? 0) > 0
			&& (int)($state['VERSION_ID'] ?? -1) === 0
			&& (int)($state['SESSION_TYPE'] ?? 0) === DocumentSession::TYPE_EDIT
			&& (int)($state['EXTERNAL_LINK_ID'] ?? -1) >= 0
			&& is_string($generation) && preg_match('/^[a-f0-9]{64}$/D', $generation) === 1;
	}

	public function check(array $state, array $placement): Result
	{
		$hostDocKey = $state['HOST_DOC_KEY'];
		$bindings = DocumentStateRepository::fetchAllForUpdate(
			DocumentInfoTable::query()->setSelect(['EXTERNAL_HASH', 'OBJECT_ID', 'VERSION_ID'])
				->where('EXTERNAL_HASH', $hostDocKey)->setLimit(self::BATCH_SIZE),
		);
		$binding = null;
		foreach ($bindings as $row)
		{
			if ((string)$row['EXTERNAL_HASH'] === $hostDocKey)
			{
				$binding = $row;

				break;
			}
		}
		if ($binding === null)
		{
			return $this->unproven('legacy_binding_missing');
		}
		if ((int)$binding['OBJECT_ID'] !== (int)$state['OBJECT_ID'] || (int)($binding['VERSION_ID'] ?? 0) !== 0)
		{
			return $this->unproven('legacy_binding_mismatch');
		}
		if ($this->repository->getPlacementRejection($state, $placement) !== null)
		{
			return $this->unproven('legacy_generation_unconfirmed');
		}

		$editorKey = $placement['editorKey'];
		$rev = $placement['rev'];
		$query = PlatformSessionTable::query()
			->setSelect([
				'ID', 'HOST_DOC_KEY', 'EDITOR_KEY', 'REV', 'STATUS',
				'DOCUMENT_SESSION_ID', 'API_SESSION_ID', 'OPEN_TOKEN',
			])
			->where('HOST_DOC_KEY', $hostDocKey)->where('EDITOR_KEY', $editorKey)->where('REV', $rev)
			->whereIn('STATUS', [PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED])
			->where('DOCUMENT_SESSION_ID', '>', 0)->whereNotNull('API_SESSION_ID')->whereNotNull('OPEN_TOKEN')
		;
		$lastId = 0;
		do
		{
			$page = (clone $query)->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(self::BATCH_SIZE);
			$rows = DocumentStateRepository::fetchAllForUpdate($page);
			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];
				if ((string)$row['HOST_DOC_KEY'] !== $hostDocKey || (string)$row['EDITOR_KEY'] !== $editorKey
					|| (int)$row['REV'] !== $rev
					|| !in_array($row['STATUS'], [
						PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED,
					], true)
					|| (int)$row['DOCUMENT_SESSION_ID'] <= 0
					|| !$this->isUuid($row['API_SESSION_ID']) || !$this->isUuid($row['OPEN_TOKEN']))
				{
					continue;
				}

				return (new Result())->setData(['proven' => true]);
			}
		}
		while (count($rows) === self::BATCH_SIZE);

		return $this->unproven('legacy_generation_unconfirmed');
	}

	private function isUuid(mixed $value): bool
	{
		return is_string($value)
			&& preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $value) === 1;
	}

	private function unproven(string $failedCheck): Result
	{
		return (new Result())->setData(['proven' => false, 'refusalCheck' => $failedCheck]);
	}
}

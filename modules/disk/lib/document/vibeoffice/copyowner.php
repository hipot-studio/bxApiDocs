<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookScopeResolver;
use Bitrix\Disk\File;
use Bitrix\Main\UserTable;

final class CopyOwner
{
	public function __construct(private readonly DocumentStateRepository $repository = new DocumentStateRepository())
	{
	}

	public function resolve(array $state, ?File $file, ?string $subject, string $editorKey, int $rev): ?int
	{
		$ownerId = $this->resolveLastEditor($state, $file, $subject, $editorKey, $rev);
		if ($ownerId !== null || $file === null)
		{
			return $ownerId;
		}

		return (new WebhookScopeResolver($this->repository, new SessionRegistry($this->repository)))
			->findReadableOriginatingOwner($state, $file, $editorKey, $rev);
	}

	public function resolveLastEditor(
		array $state,
		?File $file,
		?string $subject,
		?string $editorKey,
		?int $rev,
		bool $includeLaterPlacements = false,
		?string $departingNamespace = null,
	): ?int
	{
		$key = $state['HOST_DOC_KEY'];
		if ($subject === null || !HostDocumentKey::matchesSharedEditScope($state, $key))
		{
			return null;
		}
		if (!$this->repository->isInCurrentNamespace($state)
			&& ($departingNamespace === null
				|| !$this->repository->matchesDeliveryNamespace($state, ['NAMESPACE' => $departingNamespace])))
		{
			return null;
		}

		if ($includeLaterPlacements && $file === null)
		{
			// A missing original bypasses the saved writer's historical placement check.
			$includeLaterPlacements = $editorKey !== null && $rev !== null && SharedEditingSchema::hasColumns()
				&& $this->repository->isKnownHistoricalPlacement($state, $editorKey, $rev);
		}

		$actorId = (new SessionRegistry($this->repository))->resolveActorForPlacement(
			$key,
			$subject,
			$editorKey,
			$rev,
			includeLaterPlacements: $includeLaterPlacements,
			requireCopyEligibility: true,
			copyOriginal: $file,
		);
		if ($actorId === null || !UserTable::getRowById($actorId, ['select' => ['ID']]))
		{
			return null;
		}

		return $actorId;
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Crm;

use Bitrix\Crm\AutomatedSolution\CapabilityAccessChecker;
use Bitrix\Main\Loader;

final class AutomatedSolutionLock
{
	public function isLocked(array $documentType): bool
	{
		if (
			($documentType[0] ?? null) !== 'crm'
			|| !Loader::includeModule('crm')
			|| !class_exists(CapabilityAccessChecker::class)
		)
		{
			return false;
		}

		return CapabilityAccessChecker::getInstance()->isLockedEntityType(
			\CCrmOwnerType::ResolveID((string)($documentType[2] ?? '')),
		);
	}

	/**
	 * The type of a CRM document is the prefix of its id (DEAL_5, DYNAMIC_128_5), the way CRM itself reads it,
	 * so the document is not loaded.
	 */
	public function isDocumentLocked(array $documentId): bool
	{
		$id = (string)($documentId[2] ?? '');
		if (!str_contains($id, '_'))
		{
			return false;
		}

		return $this->isLocked([$documentId[0] ?? '', $documentId[1] ?? '', substr($id, 0, strrpos($id, '_'))]);
	}
}

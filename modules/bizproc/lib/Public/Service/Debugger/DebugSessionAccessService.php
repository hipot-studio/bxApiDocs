<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\DocumentId;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Service\Debugger\NodeDataHistoryClassifier;
use Bitrix\Main\Web\Json;

final class DebugSessionAccessService
{
	/** Checks every recorded source against current permissions, without reading its fields. */
	public function canReadSession(DebugSession $session, int $userId, array &$checkedDocuments = []): bool
	{
		$root = $session->getDocumentId();
		if ($root === null)
		{
			return false;
		}

		try
		{
			$documents = $session->getNodeDataSourceDocuments();
			if ($documents === null && (new NodeDataHistoryClassifier())->hasUnprovenNodeData($session))
			{
				return false;
			}

			$seen = [];
			foreach ([$root->toArray(), ...($documents ?? [])] as $document)
			{
				$document = \CBPHelper::parseDocumentId($document);
				$key = $userId . ':' . Json::encode($document);
				if (isset($seen[$key]))
				{
					continue;
				}
				$seen[$key] = true;
				if (!isset($checkedDocuments[$key])
					&& !$this->canReadDocument(DocumentId::createFromArray($document), $userId))
				{
					return false;
				}
				$checkedDocuments[$key] = true;
			}

			return true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * Confirms current read permission and existence of the source of a historical debug session.
	 *
	 * @param DocumentId|null $documentId The document identity stored with the session.
	 * @param int $userId The current reader.
	 * @return bool
	 */
	public function canReadDocument(?DocumentId $documentId, int $userId): bool
	{
		if ($documentId === null || $userId <= 0)
		{
			return false;
		}

		try
		{
			$complexId = \CBPHelper::parseDocumentId($documentId->toArray());
			if (!\CBPDocument::canUserOperateDocument(\CBPCanUserOperateOperation::ReadDocument, $userId, $complexId))
			{
				return false;
			}

			$documentService = \CBPRuntime::getRuntime()->getDocumentService();
			$documentService->invalidateDocumentCache($complexId);

			return $documentService->isDocumentExists($complexId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}

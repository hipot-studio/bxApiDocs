<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\FieldType;

/**
 * Admits ids of `b_file` an activity is about to hand out only when the instance came by them itself: a file
 * field of its document, a trusted output of an executed activity, a file passed at the start. `b_file` has
 * no rights of its own, so the link to the instance is what is checked. The id is matched by value, whatever
 * expression produced it: a literal, a constant or a variable holding a foreign id does not pass.
 */
final class FileAttachmentOrigin
{
	private WorkflowFileSources $sources;

	public function __construct(?WorkflowFileSources $sources = null)
	{
		$this->sources = $sources ?? new WorkflowFileSources();
	}

	/**
	 * @param bool $documentFieldsOnly Only the file fields of the document are sources: the author of the
	 *     template is unknown, and nothing else of the instance is vouched for.
	 * @return list<int> the admitted ids in the order of $fileIds
	 */
	public function filterAllowed(\CBPActivity $activity, array $fileIds, bool $documentFieldsOnly = false): array
	{
		$fileIds = $this->normalize($fileIds);
		$allowed = [];

		// cheapest first: the tree in memory, then one query to b_file, then one read of the document
		$pending = $fileIds;
		if (!$documentFieldsOnly)
		{
			$rootActivity = $activity->getRootActivity();
			$pending = $this->admit($pending, $this->sources->collectActivityOutputFileIds($rootActivity), $allowed);
			if ($pending)
			{
				$startFileIds = $this->sources->filterStartFileIds($rootActivity, $pending);
				$pending = $this->admit($pending, $startFileIds, $allowed);
			}
		}

		if ($pending)
		{
			$this->admit($pending, $this->collectDocumentFileIds($activity), $allowed);
		}

		return array_values(array_filter($fileIds, static fn(int $id) => isset($allowed[$id])));
	}

	/**
	 * Moves the pending ids found among $sourceIds into $allowed and returns the ones left.
	 *
	 * @return list<int>
	 */
	private function admit(array $pending, array $sourceIds, array &$allowed): array
	{
		$sourceIds = array_flip($sourceIds);

		$left = [];
		foreach ($pending as $fileId)
		{
			if (isset($sourceIds[$fileId]))
			{
				$allowed[$fileId] = true;
			}
			else
			{
				$left[] = $fileId;
			}
		}

		return $left;
	}

	/** @return list<int> */
	private function collectDocumentFileIds(\CBPActivity $activity): array
	{
		$documentType = $activity->getDocumentType();
		if (!is_array($documentType) || !$documentType)
		{
			return [];
		}

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$fields = $documentService->getDocumentFields($documentType);
		if (!is_array($fields))
		{
			return [];
		}

		$fileIds = [];
		foreach ($fields as $code => $field)
		{
			if (
				!is_array($field)
				|| $documentService->getFieldTypeObject($documentType, $field)?->getBaseType() !== FieldType::FILE
			)
			{
				continue;
			}

			$value = $activity->parseValue('{=Document:' . $code . '}', FieldType::FILE);
			array_push($fileIds, ...\CBPHelper::flatten($value));
		}

		return $this->normalize($fileIds);
	}

	/** @return list<int> */
	private function normalize(array $fileIds): array
	{
		$result = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = is_scalar($fileId) ? (int)$fileId : 0;
			if ($fileId > 0)
			{
				$result[$fileId] = $fileId;
			}
		}

		return array_values($result);
	}
}

<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\UI;

use Bitrix\Bizproc\FileUploader\ParametersUploaderController;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\UI\FileUploader\TempFileTable;

/**
 * The start of a workflow the values of its parameters are read for: the template, the type of the document
 * and the document itself, or none of it when the workflow is started without one.
 *
 * Only CBPDocument::startWorkflowParametersValidate() builds it, out of what the server knows, and puts it
 * into the values it reads under REQUEST_KEY. Nothing a client sends turns into it: fromRequest() takes
 * an instance only, and neither POST nor JSON can bring one.
 */
final class ParametersFileUploaderContext
{
	/** The "~" is out of [a-z0-9_] a code of a parameter is made of, so no parameter takes this key. */
	public const REQUEST_KEY = '~BIZPROC_PARAMETERS_CONTEXT';

	private const OPTION_TEMPLATE_ID = 'templateId';
	private const OPTION_DOCUMENT_TYPE = 'complexDocumentType';
	private const OPTION_DOCUMENT_ID = 'complexDocumentId';

	/** Answers of the pending-upload check, by the start, the user and the id of the file. */
	private static array $pendingFileIds = [];

	/**
	 * @param array $complexDocumentType [module, entity, type], as CONTROLLER_OPTIONS of the uploader keep it
	 * @param array|null $complexDocumentId [module, entity, id], null for a start without a document
	 */
	public function __construct(
		private readonly int $templateId,
		private readonly array $complexDocumentType,
		private readonly ?array $complexDocumentId = null,
	)
	{
	}

	public static function fromRequest(array $request): ?self
	{
		$context = $request[self::REQUEST_KEY] ?? null;

		return $context instanceof self ? $context : null;
	}

	public static function resetCaches(): void
	{
		self::$pendingFileIds = [];
	}

	public function getTemplateId(): int
	{
		return $this->templateId;
	}

	/**
	 * The CONTROL_ID main.file.input of the start form is drawn with: the form names the field
	 * "bizproc<template>_<code>", the type prefixes it with "id_", and a multiple field has no index in it.
	 */
	public function getMobileControlId(string $parameterKey): string
	{
		return 'id_bizproc' . $this->templateId . '_' . $parameterKey;
	}

	/**
	 * @param int[] $fileIds
	 * @return int[] those of the ids that are uploads of the current user through ParametersUploaderController
	 *   for this template and document, not pinned yet, in the order they were given
	 */
	public function filterPendingFileIds(array $fileIds): array
	{
		$userId = (int)(CurrentUser::get()?->getId() ?? 0);
		if ($userId <= 0 || !Loader::includeModule('ui'))
		{
			return [];
		}

		$startKey = $this->getStartKey();
		$known = self::$pendingFileIds[$startKey][$userId] ?? [];

		$candidates = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if ($fileId > 0 && !array_key_exists($fileId, $known))
			{
				$candidates[$fileId] = $fileId;
			}
		}

		if ($candidates)
		{
			$uploads = TempFileTable::getList([
				'select' => ['FILE_ID', 'CONTROLLER_OPTIONS'],
				'filter' => [
					'@FILE_ID' => array_values($candidates),
					'=CONTROLLER' => (new ParametersUploaderController([]))->getName(),
					'=UPLOADED' => true,
					'=CREATED_BY' => $userId,
				],
			]);

			$known += array_fill_keys($candidates, false);

			foreach ($uploads as $upload)
			{
				if ($this->isUploadOfThisStart($upload['CONTROLLER_OPTIONS']))
				{
					$known[(int)$upload['FILE_ID']] = true;
				}
			}

			self::$pendingFileIds[$startKey][$userId] = $known;
		}

		$pending = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if ($fileId > 0 && ($known[$fileId] ?? false))
			{
				$pending[] = $fileId;
			}
		}

		return $pending;
	}

	/** The document is matched strictly: an upload without a document fits a start without one only. */
	private function isUploadOfThisStart(mixed $options): bool
	{
		if (!is_array($options) || (int)($options[self::OPTION_TEMPLATE_ID] ?? 0) !== $this->templateId)
		{
			return false;
		}

		if (!self::isSameDocument($this->complexDocumentType, $options[self::OPTION_DOCUMENT_TYPE] ?? null))
		{
			return false;
		}

		$uploadDocumentId = $options[self::OPTION_DOCUMENT_ID] ?? null;
		if ($this->complexDocumentId === null || $uploadDocumentId === null)
		{
			return $this->complexDocumentId === null && $uploadDocumentId === null;
		}

		return self::isSameDocument($this->complexDocumentId, $uploadDocumentId);
	}

	private static function isSameDocument(array $document, mixed $other): bool
	{
		return
			is_array($other)
			&& self::isComplexId($document)
			&& self::isComplexId($other)
			&& \CBPHelper::isEqualDocument($document, $other)
		;
	}

	private static function isComplexId(array $document): bool
	{
		return isset($document[0], $document[1], $document[2])
			&& is_scalar($document[0])
			&& is_scalar($document[1])
			&& is_scalar($document[2])
		;
	}

	private function getStartKey(): string
	{
		return serialize([$this->templateId, $this->complexDocumentType, $this->complexDocumentId]);
	}
}

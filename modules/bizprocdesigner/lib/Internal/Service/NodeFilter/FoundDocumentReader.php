<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\NodeFilter;

use Bitrix\Bizproc\FieldType;

/**
 * A found document as the editor may see it: the right of the reader to read it, its title and card address,
 * and the values of its fields.
 */
final class FoundDocumentReader
{
	/**
	 * The document behind a raw identifier, when the user may read it and it still has a title. Any failure -
	 * an identifier the engine cannot address, no right, no title, a provider that threw - is null.
	 *
	 * @return array{documentId: array{string, string, string}, title: string, url: string}|null
	 */
	public function read(mixed $rawDocumentId, int $userId): ?array
	{
		try
		{
			$documentId = $this->parseDocumentId($rawDocumentId);
			if ($documentId === null)
			{
				return null;
			}

			// the order is mandatory: implementations of the title read the data bypassing the rights
			// (the provider of crm contacts selects with CHECK_PERMISSIONS => 'N'), so a title taken before
			// the check is already a leak
			if (
				!\CBPDocument::canUserOperateDocument(
					\CBPCanUserOperateOperation::ReadDocument,
					$userId,
					$documentId,
				)
			)
			{
				return null;
			}

			$documentService = \CBPRuntime::getRuntime()->getDocumentService();

			// read apart and never through getDocumentNameAndUrl(): that one answers null when either
			// half is missing, so a document type without a card would silently lose all of its items
			$title = $documentService->getDocumentName($documentId);
			if (!\CBPHelper::hasStringRepresentation($title) || (string)$title === '')
			{
				// no title means the document is gone; a missing address only costs the item its link
				return null;
			}

			$url = $documentService->getDocumentAdminPage($documentId);

			return [
				'documentId' => $documentId,
				'title' => (string)$title,
				'url' => \CBPHelper::hasStringRepresentation($url) ? (string)$url : '',
			];
		}
		catch (\Throwable)
		{
			// a provider that threw on one identifier must not empty the whole group
			return null;
		}
	}

	/**
	 * Values of the requested fields the document type publishes. The rights are not checked here.
	 *
	 * @param array{string, string, string} $documentId
	 * @param list<string> $fields
	 * @return array<string, array{
	 *     value: mixed,
	 *     type: string,
	 *     multiple: bool,
	 *     truncated: bool,
	 *     totalCount: int|null,
	 * }>
	 */
	public function readValues(array $documentId, array $fields): array
	{
		$requested = $this->normalizeFields($fields);
		if ($requested === [])
		{
			return [];
		}

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$documentType = $documentService->getDocumentType($documentId);
		$schema = $documentType === null ? [] : (array)$documentService->getDocumentFields($documentType);

		// only the fields the document type publishes are read: several providers ignore the select of
		// getDocument() and answer with the whole document, and the client asks for schema fields anyway
		$requested = array_values(array_filter(
			$requested,
			static fn(string $field): bool => array_key_exists($field, $schema),
		));
		if ($requested === [])
		{
			return [];
		}

		$document = $documentService->getDocument($documentId, $documentType, $requested);
		if (!is_array($document) && !($document instanceof \ArrayAccess))
		{
			return [];
		}

		$values = [];
		foreach ($requested as $field)
		{
			// the answer is cut to the requested fields always, not only while enable_getdocument_select
			// is off: $select is an optional part of the provider contract
			if (!$this->hasField($document, $field))
			{
				continue;
			}

			$property = is_array($schema[$field] ?? null) ? $schema[$field] : [];
			$value = $document[$field];
			$multiple = (bool)($property['Multiple'] ?? is_array($value));
			if (!$multiple && is_array($value))
			{
				// the snapshot reduces an array in a single-valued field the same way: one form of a
				// value for both sources, or the client would show a scalar field as a collection
				$value = \CBPHelper::stringify($value);
			}

			$values[$field] = [
				// no translation, no formatting, no resolving: the presentation belongs to the client
				'value' => $value,
				'type' => (string)($property['Type'] ?? '') ?: FieldType::STRING,
				// the value is read in place, so no snapshot limit has ever cut it
				'truncated' => false,
				'multiple' => $multiple,
				'totalCount' => $multiple ? count((array)$value) : null,
			];
		}

		return $values;
	}

	/**
	 * Triplet of the identifier in the shape the snapshot stores it. Anything the engine cannot address
	 * is dropped instead of being guessed at.
	 *
	 * @return array{string, string, string}|null
	 */
	private function parseDocumentId(mixed $rawDocumentId): ?array
	{
		if (!is_array($rawDocumentId) || count($rawDocumentId) < 3)
		{
			return null;
		}

		[$moduleId, $entity, $documentId] = \CBPHelper::parseDocumentId(array_values($rawDocumentId));
		if ((string)$entity === '' || (string)$documentId === '')
		{
			return null;
		}

		return [(string)$moduleId, (string)$entity, (string)$documentId];
	}

	/**
	 * A field the document has no value cell for at all is left out of the map entirely, which the
	 * client tells from an empty value. A provider answering with a lazy collection can only report
	 * the cell through isset(), so for such a provider a null value reads as an absent field.
	 */
	private function hasField(array|\ArrayAccess $document, string $field): bool
	{
		return is_array($document) ? array_key_exists($field, $document) : $document->offsetExists($field);
	}

	/**
	 * @return list<string>
	 */
	private function normalizeFields(array $fields): array
	{
		$normalized = [];
		foreach ($fields as $field)
		{
			if (is_string($field) && $field !== '')
			{
				$normalized[$field] = $field;
			}
		}

		return array_values($normalized);
	}
}

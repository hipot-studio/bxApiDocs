<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

final class DocumentSource
{
	public const NONE = 'none';
	public const CREATE = 'create';
	public const SELECT = 'select';

	/**
	 * @param bool $needsDocument False for the document-less type, which runs on the pseudo document of its instance.
	 * @param string[] $createFieldNames Fields of the document the module declares for the form creating it.
	 * @param string|null $selectorEntityId Entity of `ui.entity-selector` the module declares for the document.
	 * @param string|null $createActivityClass Create activity whose form and parsing make the created document.
	 * @param array $selectorOptions Options of the selector entity the module declares along with it.
	 * @param bool $emptyDocumentOutputs The module declares the document outputs of the trigger may stay empty
	 *     when the run goes without a document.
	 * @param bool $createActivityTranslatesValues The create activity gives the values of its inputs by the ID
	 *     of a document.
	 */
	public function __construct(
		public readonly bool $needsDocument,
		public readonly bool $canCreate = false,
		public readonly bool $canSelect = false,
		public readonly array $createFieldNames = [],
		public readonly ?string $selectorEntityId = null,
		public readonly ?string $createActivityClass = null,
		public readonly array $selectorOptions = [],
		public readonly bool $emptyDocumentOutputs = false,
		public readonly bool $createActivityTranslatesValues = false,
	)
	{
	}

	public function isAvailable(): bool
	{
		return !$this->needsDocument || $this->canCreate || $this->canSelect;
	}

	public function getDefault(): string
	{
		if (!$this->needsDocument)
		{
			return self::NONE;
		}

		return $this->canCreate ? self::CREATE : self::SELECT;
	}

	public function supports(string $source): bool
	{
		return match ($source)
		{
			self::NONE => !$this->needsDocument,
			self::CREATE => $this->canCreate,
			self::SELECT => $this->canSelect,
			default => false,
		};
	}
}

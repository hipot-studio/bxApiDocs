<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

/**
 * Admission to a node settings operation of a Nodes template, issued by NodeSettingsAccess only after the
 * template right has been checked. A foreign document type inside the admitted operation is answered by its
 * registration as a document alone: the template right replaces CreateWorkflow on that type.
 */
final class NodeSettingsGrant
{
	/** @var array<string, bool> */
	private array $foreignTypeAnswers = [];

	public function __construct(
		private readonly int $templateId,
		private readonly array $documentType,
		private readonly \Closure $isRegisteredDocumentType,
	)
	{
	}

	public function getTemplateId(): int
	{
		return $this->templateId;
	}

	/**
	 * The document type the operation is admitted in: the type of the template or the admitted type of the node.
	 */
	public function getDocumentType(): array
	{
		return $this->documentType;
	}

	public function allowsForeignDocumentType(array $documentType): bool
	{
		$key = implode('|', array_map(strval(...), array_values($documentType)));

		return $this->foreignTypeAnswers[$key] ??= $this->isRegistered($documentType);
	}

	private function isRegistered(array $documentType): bool
	{
		try
		{
			return (bool)($this->isRegisteredDocumentType)($documentType);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}

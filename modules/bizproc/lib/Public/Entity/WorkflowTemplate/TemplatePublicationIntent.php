<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowTemplate;

/**
 * The explicit wish of a caller that a write of a template is a publication of its common version. Only a write
 * carrying it is told about after its commit; any other write of the same template stays silent.
 */
final readonly class TemplatePublicationIntent
{
	public function __construct(
		public TemplatePublicationSource $source,
		public TemplatePublicationMode $mode,
	)
	{
	}

	public static function editor(TemplatePublicationMode $mode): self
	{
		return new self(TemplatePublicationSource::Editor, $mode);
	}

	/**
	 * A publication through REST never stops the running processes.
	 */
	public static function rest(): self
	{
		return new self(TemplatePublicationSource::Rest, TemplatePublicationMode::Regular);
	}
}

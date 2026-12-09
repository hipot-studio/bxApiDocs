<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\WorkflowTemplate;

use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication;
use Bitrix\Main\Event;

/**
 * Sent once per publication of the common version of a template, after the publication is committed. Only the
 * publications made with an explicit intent are told about: from the editor, with or without the stop of the
 * running processes, and through REST.
 */
final class WorkflowTemplatePublishedEvent extends Event
{
	public const MODULE_ID = 'bizproc';
	public const TYPE = 'OnWorkflowTemplatePublished';

	public const PARAMETER_PUBLICATION = 'publication';

	public function __construct(TemplatePublication $publication)
	{
		parent::__construct(
			self::MODULE_ID,
			self::TYPE,
			[
				self::PARAMETER_PUBLICATION => $publication,
			],
		);
	}

	public function getPublication(): TemplatePublication
	{
		return $this->getParameter(self::PARAMETER_PUBLICATION);
	}
}

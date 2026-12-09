<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowTemplate;

/**
 * Where the publication of the common version of a template came from.
 */
enum TemplatePublicationSource: string
{
	case Editor = 'editor';
	case Rest = 'rest';
}

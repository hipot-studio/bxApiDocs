<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowTemplate;

/**
 * How the common version of a template was published: as an ordinary publication, or with the running processes
 * of the previous version stopped.
 */
enum TemplatePublicationMode: string
{
	case Regular = 'regular';
	case WithStop = 'with_stop';
}

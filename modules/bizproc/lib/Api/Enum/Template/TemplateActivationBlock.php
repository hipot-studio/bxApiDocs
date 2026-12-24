<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Enum\Template;

/**
 * Why a template asked to be put to work stays off: the activation of such a copy belongs to its own flow.
 */
enum TemplateActivationBlock: string
{
	// A copy of an AI agent awaiting the confirmation of its launch: the launch puts it to work.
	case LaunchPending = 'launchPending';
	// A copy of a managed system AI agent outside the enabled state: its lifecycle puts it to work.
	case ManagedSystemAgent = 'managedSystemAgent';
}

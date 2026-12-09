<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

/**
 * How far the document type of a node settings request may stray from the type of its Nodes template.
 */
enum NodeSettingsAccessMode
{
	/** The request works in the document type of the template only. */
	case Strict;
	/** The request may work in any registered document type a node publishes. */
	case NodeDocument;
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Template;

/**
 * What a write of a template publishes: the first common version, a repeated one, a version for a pilot
 * audience, or nothing at all.
 */
enum PublicationKind: string
{
	case First = 'first';
	case Repeat = 'repeat';
	case Pilot = 'pilot';
	case None = 'none';
}

<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

/**
 * Which of the four ranked signals decided a group's proposed successor
 * ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\SuccessorPicker}), in the order they are
 * weighed: a group of two or more compares its members by FULLNESS first, then HISTORY, then
 * FRESHNESS, and only on a full tie by AGE.
 *
 * The value travels to the client as a bare category, never a sentence — wording the explanation
 * for the person using the tool is the client's job, not the server's.
 */
enum SuccessorReason: string
{
	case FULLNESS = 'fullness';
	case HISTORY = 'history';
	case FRESHNESS = 'freshness';
	case AGE = 'age';
}


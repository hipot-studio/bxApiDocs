<?php
declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Agents;

use Bitrix\AiAssistant\Model\JwtRevocationTable;
use Bitrix\Main\Type\DateTime;

class JWTRevocationTableCleanerAgent
{
	public static function clean(): string
	{
		// Only records of tokens that have expired on their own: a record dropped any earlier
		// makes the revoked token pass again for the rest of its lifetime.
		JwtRevocationTable::deleteByFilter(['<=EXPIRES_AT' => new DateTime()]);

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}
}
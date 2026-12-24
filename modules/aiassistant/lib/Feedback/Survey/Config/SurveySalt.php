<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Config;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Security\Random;

/**
 * The secret that hides the user behind the anonymous key of the survey: one value per portal,
 * shared by the analytics and by the sampling of the audience, so that both speak of the same
 * person by the same key.
 *
 * It is the own random value of the survey and not the public hash key of the license: that key
 * the portal prints into its own pages, and with it in hand a dictionary of user ids turns every
 * anonymous key back into a person - exactly what PRD sections 6 and 7 promise cannot happen.
 * This value is never shown anywhere and never leaves the portal.
 *
 * Born on the first read and kept in the options of the module from then on. Two requests that
 * find the option empty at the same moment write two different values and the later write wins:
 * the request that lost hands out keys of a dead salt for its own lifetime, which costs a handful
 * of events their join and nothing more.
 */
final class SurveySalt
{
	public const OPTION_NAME = 'feedback_survey_salt';

	/** Long enough that the salt cannot be searched for by the keys it produces. */
	public const LENGTH = 32;

	private const MODULE_ID = 'aiassistant';

	public static function get(): string
	{
		$salt = (string)Option::get(self::MODULE_ID, self::OPTION_NAME, '');
		if ($salt !== '')
		{
			return $salt;
		}

		$salt = Random::getString(self::LENGTH, true);
		Option::set(self::MODULE_ID, self::OPTION_NAME, $salt);

		return $salt;
	}
}

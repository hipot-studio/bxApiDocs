<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

/**
 * The closed set of refusals a write of a system field setting reports.
 *
 * The case name is the code that leaves the domain: it travels as {@see Error::getCode()}, and a
 * consumer recovers it with `SystemFieldError::tryFrom($error->getCode())`. Every refusal of
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard} is one of these, and a command
 * carries exactly one of them - the first check that did not pass.
 *
 * The two groups of {@see self::isPermissionRefusal()} are told apart because a consumer acts on them
 * differently. A refusal of the group "permission" is a message to the user about rights. A refusal of
 * the group "subject" means the item should not have been offered by the form at all: the client and
 * the server disagree about what is configurable, and a message about rights would send the
 * administrator looking for a right nobody is missing.
 *
 * @internal
 */
enum SystemFieldError: string
{
	/** No right of an administrator of the entity type in this pipeline. */
	case PERMISSION_DENIED = 'PERMISSION_DENIED';

	/** The switch of the feature is off on this portal. */
	case FEATURE_DISABLED = 'FEATURE_DISABLED';

	/** The pipeline of the request does not belong to the entity type. */
	case CATEGORY_NOT_IN_ENTITY_TYPE = 'CATEGORY_NOT_IN_ENTITY_TYPE';

	/** The name does not translate into a canonical one - the field is outside the border of the setting. */
	case FIELD_UNKNOWN = 'FIELD_UNKNOWN';

	/** The field carries the mark "never configurable", or the registry knows no such field. */
	case FIELD_NOT_CONFIGURABLE = 'FIELD_NOT_CONFIGURABLE';

	/** The field is in the stop list of the descriptions. */
	case DESCRIPTION_NOT_CONFIGURABLE = 'DESCRIPTION_NOT_CONFIGURABLE';

	/**
	 * An access code the storage may not take from a client: the service code that lifts the level of
	 * all pipelines, an empty one, one longer than the column - the platform would store it cut short,
	 * and a cut code addresses somebody else - and one of a kind {@see AccessCodePrefix} does not know,
	 * which addresses nobody at all.
	 */
	case ACCESS_CODE_NOT_ALLOWED = 'ACCESS_CODE_NOT_ALLOWED';

	/** The text of the description is longer than the limit the form itself keeps. */
	case DESCRIPTION_TOO_LONG = 'DESCRIPTION_TOO_LONG';

	/**
	 * Whether the refusal is about the right of the user rather than about the subject of the write.
	 */
	public function isPermissionRefusal(): bool
	{
		return match ($this)
		{
			self::PERMISSION_DENIED, self::FEATURE_DISABLED => true,
			default => false,
		};
	}

	/**
	 * An empty text on a portal the phrase has not been translated for yet is the wanted answer: the
	 * code of the refusal is what a consumer acts on, and a missing phrase must not turn a refusal into
	 * a failure of the request.
	 */
	public function getMessage(): string
	{
		Loc::loadMessages(__FILE__);

		return (string)Loc::getMessage('CRM_V2_SYSTEM_FIELD_ERROR_' . $this->value);
	}

	public function toError(): Error
	{
		return new Error($this->getMessage(), $this->value);
	}
}

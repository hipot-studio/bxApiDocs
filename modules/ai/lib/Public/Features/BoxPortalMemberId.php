<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Feature flag of the boxed portal identity: with it on, a boxed install names itself in the outbound
 * AI requests by its public license hash; with it off a boxed install sends no
 * member id at all. The cloud ignores the flag. Read through Bitrix\AI\Public\Service\PortalMemberId.
 *
 * The code of the feature is the fully qualified name of this class.
 *
 * It lives only in Main\Config\Feature and is not an option of the module.
 *
 * A self-declared member id is trusted by nobody but the shared signing secret, so the flag is a
 * deliberate security exception: it is meant to be switched on only on the company's own portal until
 * the trust in boxed member ids is settled separately.
 *
 * Never released, so it ships disabled and has no updater.
 */
final class BoxPortalMemberId extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

use Bitrix\Bizproc\Public\Feature\Consultation\ConsultationFormFlag;

/**
 * The single source of the rollout flag of the consultation button: both pages that show the button read
 * the flag through this class only, so lifting the flag is one edit.
 *
 * Asked inside the request of the user only: outside one there is no current user, the rules the flag is
 * resolved by never match, and the context the answer is remembered in sticks to whoever came first. A
 * background caller that ever needs the answer passes its context explicitly.
 */
final class ConsultationFormFeature
{
	public static function isEnabled(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(ConsultationFormFlag::class);
	}
}

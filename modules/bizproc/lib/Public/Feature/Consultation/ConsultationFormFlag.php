<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Consultation;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The consultation button in the toolbar of the pages of AI agents and business processes: one flag closes
 * the button on both pages, so neither page offers the partner form while the other one does not.
 *
 * The code of the flag is the name of this class: renaming it drops the value stored for the flag and the
 * rules it is resolved by.
 *
 * The button is released and on by default, so a portal without a stored value of the flag shows it. The
 * value stored on a portal still decides: it outweighs the default, and `Feature::disable()` removes the
 * button. Rules for users are resolved the way the core resolves them.
 */
final class ConsultationFormFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Template;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The summary of the health of the automation over the catalogue of the templates of the processes.
 *
 * Closes the whole surface of the feature - the block the page draws and the action of the component that
 * hands it the numbers alike - so a portal it is off on refuses the action on the server and does not
 * merely leave the block out of the markup.
 *
 * The counting of the starts is left outside the flag on purpose: the metric of the starts of the week is
 * read off a history that has to be accumulated, and a portal that began counting only when the flag was
 * turned on would answer with nothing for the seven days after.
 *
 * Off by default, as an unreleased feature should be: the flag is turned on per portal for the rollout and,
 * when the feature ships to the box, `enabledByDefault()` returns true before the checks are removed from
 * the code at all.
 */
final class AutomationHealthFlag extends AbstractFlag
{
}

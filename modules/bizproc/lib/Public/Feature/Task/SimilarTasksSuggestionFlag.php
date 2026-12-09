<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Task;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The offer to finish the tasks of the queue that expect the same decision as the one just finished.
 *
 * Closes the whole surface of the feature - the actions that look the queue over and remember the answer
 * of the user alike - so a portal it is off on refuses the action on the server and does not merely leave
 * the offer out of the markup.
 *
 * The path of a single task and the batch execution stay outside the flag on purpose: both of them are the
 * behaviour the portal had before the feature, and the flag decides whether the offer follows, never
 * whether a task can be finished at all.
 *
 * Off by default, as an unreleased feature should be: the flag is turned on per portal for the rollout and,
 * when the feature ships to the box, `enabledByDefault()` returns true before the checks are removed from
 * the code at all.
 */
final class SimilarTasksSuggestionFlag extends AbstractFlag
{
}

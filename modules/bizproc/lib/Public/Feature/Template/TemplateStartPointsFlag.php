<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Template;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The start points of the catalogue of the templates of the processes: the column and the field of the filter.
 *
 * Closes the whole surface on the server: on a portal it is off on, the column and the values of the field are
 * not computed, and a value of a start point that comes from a saved preset, the filter, the request or an ajax
 * call does not narrow the list.
 *
 * Off by default, as an unreleased feature should be: the flag is turned on per portal for the rollout and,
 * when the feature ships to the box, `enabledByDefault()` returns true before the checks are removed from
 * the code at all.
 */
final class TemplateStartPointsFlag extends AbstractFlag
{
}

<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Workflow;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Diagnostics of a production run on the scheme of the designer and the journal of the node progress of
 * `TYPE=Nodes` templates it reads. Off by default: switched on once the journal volume per run is measured.
 */
final class RunDiagnosticsFlag extends AbstractFlag
{
}

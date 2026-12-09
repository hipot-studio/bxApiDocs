<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Workflow;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The chat of a process in place of the forum comments. Off by default: a portal is switched over once the
 * feature is accepted. Read through {@see \Bitrix\Bizproc\Integration\Im\WorkflowChatFeature} only.
 */
final class WorkflowChatFlag extends AbstractFlag
{
}

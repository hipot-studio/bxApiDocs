<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Exception\Workflow;

/**
 * A run went through more steps in one wake-up than its root allows. An invalid operation as before, so every
 * existing catch of one still catches it; the class only tells the limit apart from other invalid operations.
 */
final class ExecLimitExceededException extends \CBPInvalidOperationException
{
}
